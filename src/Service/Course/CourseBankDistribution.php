<?php

namespace App\Service\Course;

use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\CourseCategory;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptPayment;
use App\Entity\User;
use App\Repository\BankCategoryRepository;
use App\Repository\CourseReceiptPaymentRepository;
use App\Service\FrenchNumber;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Repartition de la depense d'un ticket entre les categories de la Banque: ce que chaque famille des
 * Courses pese dans le ticket (categoryTotals), le controle fait avant d'ecrire (unfiled, assertLeavable), et
 * l'ecriture de la repartition sur une operation (applyCategoriesOf), y compris quand elle est partagee
 * par plusieurs tickets. CourseReceiptReviewService valide et ecrit le ticket lui-meme.
 */
final class CourseBankDistribution
{
    public function __construct(
        private readonly CourseReceiptPaymentRepository $paymentRepository,
        private readonly BankCategoryRepository $bankCategoryRepository,
        private readonly CourseBankBridge $bankBridge,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseBankFallback $fallback,
    ) {
    }

    /**
     * Montant paye par categorie de la Banque pour tout le ticket. Les lignes d'ajustement sans
     * categorie sont reparties au prorata; la somme rendue est exactement le total a payer.
     *
     * @param list<array{kind:string, category:?CourseCategory, paid:float}> $lines
     * @return list<array{category: BankCategory, cents: int}>
     */
    public function categoryTotals(array $lines, float $totalToPay): array
    {
        $byParent = [];
        foreach ($lines as $line) {
            $parent = $line['category']?->getParentCategory();
            if ($parent === null) {
                continue;
            }
            $key = $parent->getPublicId();
            $byParent[$key] ??= ['category' => $parent, 'cents' => 0];
            $byParent[$key]['cents'] += (int) round($line['paid'] * 100);
        }
        // Une categorie dont le solde est nul ou negatif (consigne rendue) ne porte rien.
        $byParent = array_filter($byParent, static fn (array $entry): bool => $entry['cents'] > 0);
        if ($byParent === []) {
            return [];
        }

        return $this->allocate(array_values($byParent), (int) round($totalToPay * 100));
    }

    /**
     * Ecrit sur une operation la repartition par categorie de tous les tickets qui la portent: chaque
     * paiement y apporte les categories de son ticket, au prorata; ce qu'aucun ticket ne porte encore
     * (operation partagee dont un ticket n'est pas confirme) garde la categorie que l'operation avait.
     * Un virement interne n'est jamais reecrit.
     *
     * @param bool $withReceipt faux quand ce ticket quitte l'operation: seuls les autres comptent
     * @return int nombre de paiements pris en compte
     *
     * @throws CourseBankCategoryMissing si un montant n'a pas de categorie; levee avant toute ecriture
     */
    public function applyCategoriesOf(User $user, BankTransaction $transaction, CourseReceipt $receipt, bool $withReceipt): int
    {
        if ($transaction->isTransfer()) {
            return 0;
        }
        $expected = $this->expected($user, $transaction, $receipt, $withReceipt);
        $this->assertCovered($user, $transaction, $expected['missing'], $expected['archived']);
        if ($expected['payments'] > 0) {
            $this->bankBridge->applyCategories($user, $transaction, array_map(static fn (array $entry): array => ['category' => $entry['category'], 'amount' => $entry['cents'] / 100], $expected['shares']));
        }

        return $expected['payments'];
    }

    /**
     * Verifie qu'un ticket peut etre detache d'une operation partagee. A appeler avant toute ecriture.
     *
     * @throws CourseBankCategoryMissing si la part des autres tickets n'a pas de categorie
     */
    public function assertLeavable(User $user, BankTransaction $transaction, CourseReceipt $receipt): void
    {
        if ($transaction->isTransfer()) {
            return;
        }
        $expected = $this->expected($user, $transaction, $receipt, false);
        $this->assertCovered($user, $transaction, $expected['missing'], $expected['archived']);
    }

    /**
     * Montant, en euros, sans categorie active de la Banque: famille rattachee a une categorie archivee, ticket compose
     * uniquement d'ajustements sans famille, ou reste non categorise d'une operation superieure a ses tickets. Il
     * recoit la categorie du ticket; a defaut, celle du compte, sauf si une categorie archivee est en cause. Calcul
     * sans ecriture. Le reste de l'operation suit la categorie deja choisie pour un autre de ses tickets: elle n'est
     * pas redemandee.
     *
     * @param list<array{category: BankCategory, cents: int}>                                                          $totals
     * @param list<array{amount: float, operationAmount: float, account: ?\App\Entity\BankAccount, operation: ?BankTransaction}> $payments sans ceux dont la repartition est gardee; operationAmount: montant qu'aura l'operation
     *
     * @return array{amount: float, rest: float, archived: list<string>} rest: part de amount qui n'est pas de ce ticket mais du reste d'une operation; archived: noms des categories archivees concernees
     *
     * @throws CourseBankCategoryMissing si la part d'un autre ticket de l'operation n'a pas de categorie active
     */
    public function unfiled(User $user, CourseReceipt $receipt, array $totals, array $payments): array
    {
        $missing = 0;
        $rest = 0;
        $archived = [];
        $done = [];
        foreach ($payments as $payment) {
            if ($payment['account'] === null) {
                continue;
            }
            $transaction = $payment['operation'];
            if ($transaction === null) {
                $cents = (int) round($payment['amount'] * 100);
                $shared = $this->share([['cents' => $cents, 'totals' => $totals, 'category' => null, 'chosen' => null, 'own' => true]], $cents, null);
                $missing += $shared['own'];
                $archived = [...$archived, ...$shared['ownArchived']];
                continue;
            }
            if (isset($done[$transaction->getPublicId()])) {
                continue;
            }
            $done[$transaction->getPublicId()] = true;
            $parts = [];
            $state = null;
            $chosen = null;
            foreach ($this->paymentRepository->findForTransaction($user, $transaction, $receipt) as $other) {
                $parts[] = $this->part($user, $other);
                $chosen ??= $this->chosen($other->getReceipt());
                $state ??= $other->isAttachedExisting() ? $other->getPreviousState() : null;
            }
            foreach ($receipt->getPayments() as $own) {
                $state ??= $own->getBankTransaction() === $transaction && $own->isAttachedExisting() ? $own->getPreviousState() : null;
            }
            foreach ($payments as $own) {
                if ($own['operation'] === $transaction) {
                    $parts[] = ['cents' => (int) round($own['amount'] * 100), 'totals' => $totals, 'category' => null, 'chosen' => null, 'own' => true];
                }
            }
            $shared = $this->share($parts, (int) round($payment['operationAmount'] * 100), $this->categoryBefore($user, $transaction, $state) ?? $chosen, $chosen);
            $this->assertCovered($user, $transaction, $shared['others'], $shared['othersArchived']);
            $missing += $shared['own'];
            $rest += $shared['rest'];
            $archived = [...$archived, ...$shared['ownArchived']];
        }

        return ['amount' => $missing / 100, 'rest' => $rest / 100, 'archived' => array_values(array_unique($archived))];
    }

    /**
     * Exception decrivant le montant sans categorie active de la Banque: part de ce ticket, et reste de son operation
     * qu'aucun ticket ne porte.
     *
     * @param list<string> $archived
     * @param float        $rest     part de $amount qui vient du reste de l'operation
     */
    public function ask(User $user, float $amount, array $archived = [], float $rest = 0.0): CourseBankCategoryMissing
    {
        $euros = static fn (float $value): string => FrenchNumber::money($value);
        $what = match (true) {
            $rest < 0.005 => $euros($amount) . ' de ce ticket',
            $amount - $rest < 0.005 => $euros($rest) . ' de l\'opération de la Banque, qu\'aucun ticket ne porte,',
            default => sprintf('%s (%s de ce ticket et %s de l\'opération de la Banque qu\'aucun ticket ne porte)', $euros($amount), $euros($amount - $rest), $euros($rest)),
        };

        return new CourseBankCategoryMissing(sprintf(
            '%s n\'ont pas de catégorie %sde la Banque : %s. À vous de dire dans quelle catégorie les mettre.',
            $what,
            $archived !== [] ? 'active ' : '',
            $this->cause($user, $archived),
        ), $amount, $archived, $rest);
    }

    /** @param list<string> $archived */
    private function assertCovered(User $user, BankTransaction $transaction, int $missing, array $archived): void
    {
        if ($missing > 0) {
            throw new CourseBankCategoryMissing(sprintf(
                'Rien n\'a été changé : %s de l\'opération du %s n\'ont pas de catégorie %sde la Banque, car %s. %s',
                FrenchNumber::money($missing / 100),
                $transaction->getDate()->format('d/m/Y'),
                $archived !== [] ? 'active ' : '',
                $this->cause($user, $archived),
                $archived !== []
                    ? 'Rattachez la famille concernée à une catégorie active dans Courses, « Familles et sous-catégories », ou corrigez le ticket pour en choisir une.'
                    : 'Choisissez celle à prendre à sa place dans Courses, « Familles et sous-catégories ».',
            ), $missing / 100, $archived);
        }
    }

    /** @param list<string> $archived */
    private function cause(User $user, array $archived): string
    {
        return match (count($archived)) {
            0 => 'aucune famille ne les range, et ' . $this->fallback->reason($user),
            1 => sprintf('la catégorie « %s » de la Banque est archivée', $archived[0]),
            default => sprintf('les catégories %s de la Banque sont archivées', implode(', ', array_map(static fn (string $name): string => '« ' . $name . ' »', $archived))),
        };
    }

    /**
     * En quoi la repartition d'une operation dans la Banque n'est pas celle des tickets qui la portent: null quand elle
     * est la meme (a comparer une fois tout enregistre).
     *
     * @return array{bank: array<string, float>, receipt: array<string, float>, retouched: bool}|null montants par categorie de la Banque; retouched: modifiee dans la Banque depuis que le ticket l'a ecrite
     */
    public function difference(User $user, BankTransaction $transaction, CourseReceipt $receipt): ?array
    {
        if ($transaction->isTransfer()) {
            return null;
        }
        $expected = $this->expected($user, $transaction, $receipt, true);
        // Un montant sans categorie rend la repartition attendue indeterminee.
        if ($expected['payments'] === 0 || $expected['shares'] === [] || $expected['missing'] > 0) {
            return null;
        }
        $before = $this->bankBridge->snapshot($transaction);
        $rows = $before['splits'] !== [] ? $before['splits'] : [['category' => $before['category'], 'amount' => $transaction->getAbsoluteAmount()]];
        [$bank, $names, $wanted] = [[], [], []];
        foreach ($rows as $row) {
            $key = (string) $row['category'];
            $category = $key !== '' ? $this->bankCategoryRepository->findOneForUserByPublicId($user, $key) : null;
            $names[$key] = $category?->getName() ?? 'Sans catégorie';
            $bank[$key] = ($bank[$key] ?? 0) + (int) round($row['amount'] * 100);
        }
        foreach ($expected['shares'] as $share) {
            $names[$share['category']->getPublicId()] = $share['category']->getName();
            $wanted[$share['category']->getPublicId()] = $share['cents'];
        }
        ksort($bank);
        ksort($wanted);
        if ($bank === $wanted) {
            return null;
        }
        $named = static function (array $cents) use ($names): array {
            arsort($cents);
            $amounts = [];
            foreach ($cents as $key => $value) {
                $amounts[$names[$key]] = ($amounts[$names[$key]] ?? 0.0) + $value / 100;
            }

            return $amounts;
        };

        return ['bank' => $named($bank), 'receipt' => $named($wanted), 'retouched' => $this->bankBridge->isRetouched($transaction)];
    }

    /**
     * L'operation n'a pas, dans la Banque, la repartition que donnent ses tickets avec le rattachement actuel de leurs
     * familles, une categorie archivee depuis comptant pour elle-meme.
     */
    public function differs(User $user, BankTransaction $transaction, CourseReceipt $receipt): bool
    {
        if ($transaction->isTransfer()) {
            return true;
        }
        $expected = $this->expected($user, $transaction, $receipt, true, true);
        $before = $this->bankBridge->snapshot($transaction);
        [$bank, $wanted] = [[], []];
        foreach ($before['splits'] !== [] ? $before['splits'] : [['category' => $before['category'], 'amount' => $transaction->getAbsoluteAmount()]] as $row) {
            $bank[(string) $row['category']] = ($bank[(string) $row['category']] ?? 0) + (int) round($row['amount'] * 100);
        }
        foreach ($expected['shares'] as $share) {
            $wanted[$share['category']->getPublicId()] = $share['cents'];
        }
        ksort($bank);
        ksort($wanted);

        return $bank !== $wanted;
    }

    /**
     * Ce que les tickets qui portent une operation y ecrivent, par categorie de la Banque (rien n'est ecrit ici).
     *
     * @param bool $archivedToo une categorie archivee garde sa part au lieu d'etre remplacee ou de manquer
     *
     * @return array{payments: int, shares: list<array{category: BankCategory, cents: int}>, missing: int, archived: list<string>} missing: centimes sans categorie active; shares + missing = montant de l'operation. archived: noms des categories archivees concernees
     */
    private function expected(User $user, BankTransaction $transaction, CourseReceipt $receipt, bool $withReceipt, bool $archivedToo = false): array
    {
        $payments = $this->paymentRepository->findForTransaction($user, $transaction, $receipt);
        if ($withReceipt) {
            foreach ($receipt->getPayments() as $payment) {
                if ($payment->getBankTransaction() === $transaction) {
                    $payments[] = $payment;
                }
            }
        }
        if ($payments === []) {
            return ['payments' => 0, 'shares' => [], 'missing' => 0, 'archived' => []];
        }

        $parts = [];
        $state = null;
        $chosen = null;
        foreach ($payments as $payment) {
            $parts[] = $this->part($user, $payment);
            $state ??= $payment->isAttachedExisting() ? $payment->getPreviousState() : null;
            $chosen ??= $this->chosen($payment->getReceipt());
        }
        $shared = $this->share($parts, (int) round($transaction->getAbsoluteAmount() * 100), $this->categoryBefore($user, $transaction, $state) ?? $chosen ?? $this->fallback->get($user), $chosen, $archivedToo);

        return [
            'payments' => count($payments), 'shares' => $shared['shares'], 'missing' => $shared['own'] + $shared['others'],
            'archived' => array_values(array_unique([...$shared['ownArchived'], ...$shared['othersArchived']])),
        ];
    }

    /** @return array{cents: int, totals: list<array{category: BankCategory, cents: int}>, category: ?BankCategory, chosen: ?BankCategory, own: bool} */
    private function part(User $user, CourseReceiptPayment $payment): array
    {
        $owner = $payment->getReceipt();
        $lines = [];
        foreach ($owner?->getLines() ?? [] as $line) {
            $lines[] = ['kind' => $line->getKind(), 'category' => $line->getCategory(), 'paid' => $line->getPaidAmount()];
        }

        return [
            'cents' => (int) round($payment->getAmount() * 100),
            'totals' => $this->categoryTotals($lines, (float) $owner?->getTotalAmount()),
            'category' => $this->chosen($owner) ?? $this->fallback->get($user),
            'chosen' => $this->chosen($owner),
            'own' => false,
        ];
    }

    private function chosen(?CourseReceipt $receipt): ?BankCategory
    {
        $category = $receipt?->getFallbackBankCategory();

        return $category === null || $category->isArchived() ? null : $category;
    }

    /**
     * La categorie d'avant le premier rattachement, que garde ce qu'aucun ticket ne porte encore: null si l'operation
     * n'en avait pas. Sans etat connu (operation creee par un ticket), celle qu'elle porte.
     *
     * @param array<string, mixed>|null $state
     */
    private function categoryBefore(User $user, BankTransaction $transaction, ?array $state): ?BankCategory
    {
        if ($state === null) {
            return $transaction->getCategory();
        }

        return is_string($state['category'] ?? null) ? $this->bankCategoryRepository->findOneForUserByPublicId($user, $state['category']) : null;
    }

    /**
     * Partage le montant d'une operation entre les paiements qui la portent. Invariant: shares + own + others = montant
     * de l'operation (own: part sans categorie du ticket en cours et du reste; others: celle des autres tickets).
     *
     * @param list<array{cents: int, totals: list<array{category: BankCategory, cents: int}>, category: ?BankCategory, chosen: ?BankCategory, own: bool}> $parts category: pour un ticket sans famille; chosen: categorie propre au ticket, qui remplace une categorie archivee
     * @param BankCategory|null $rest       categorie de ce qu'aucun paiement ne porte
     * @param BankCategory|null $restChosen categorie qui remplace $rest si elle est archivee
     * @param bool              $archivedToo une categorie archivee garde sa part
     *
     * @return array{shares: list<array{category: BankCategory, cents: int}>, own: int, others: int, rest: int, ownArchived: list<string>, othersArchived: list<string>} rest: part de own que ne porte aucun paiement
     */
    private function share(array $parts, int $operationCents, ?BankCategory $rest, ?BankCategory $restChosen = null, bool $archivedToo = false): array
    {
        $byCategory = [];
        $missing = ['own' => 0, 'others' => 0];
        $archived = ['own' => [], 'others' => []];
        $add = static function (?BankCategory $category, int $cents, bool $own, ?BankCategory $chosen) use (&$byCategory, &$missing, &$archived, $archivedToo): void {
            if ($cents <= 0) {
                return;
            }
            if ($category !== null && $category->isArchived() && !$archivedToo) {
                if ($chosen === null) {
                    $archived[$own ? 'own' : 'others'][] = $category->getName();
                }
                $category = $chosen;
            }
            if ($category === null) {
                $missing[$own ? 'own' : 'others'] += $cents;

                return;
            }
            $byCategory[$category->getPublicId()] ??= ['category' => $category, 'cents' => 0];
            $byCategory[$category->getPublicId()]['cents'] += $cents;
        };
        $covered = 0;
        foreach ($parts as $part) {
            // Un ticket seul sur son operation la couvre en entier; sinon chacun sa part.
            $cents = count($parts) === 1 && $part['cents'] >= $operationCents ? $operationCents : min($part['cents'], $operationCents - $covered);
            $shares = $this->allocate($part['totals'], $cents);
            if ($shares === []) {
                $add($part['category'], $cents, $part['own'], $part['chosen']);
            }
            foreach ($shares as $share) {
                $add($share['category'], $share['cents'], $part['own'], $part['chosen']);
            }
            $covered += $cents;
        }
        $ownParts = $missing['own'];
        $add($rest, $operationCents - $covered, true, $restChosen);

        return ['shares' => array_values($byCategory), 'own' => $missing['own'], 'others' => $missing['others'], 'rest' => $missing['own'] - $ownParts, 'ownArchived' => $archived['own'], 'othersArchived' => $archived['others']];
    }

    /**
     * Operations de ces tickets dont la repartition a ete retouchee dans la Banque: elles la gardent quand une famille
     * change. A demander avant toute reecriture.
     *
     * @param iterable<CourseReceipt> $receipts
     *
     * @return array<int, true> par identifiant d'operation
     */
    public function retouched(iterable $receipts): array
    {
        $kept = [];
        foreach ($receipts as $receipt) {
            foreach ($receipt->getPayments() as $payment) {
                $transaction = $payment->getBankTransaction();
                if ($transaction !== null && !$transaction->isArchived() && !isset($kept[(int) $transaction->getId()]) && $this->bankBridge->isRetouched($transaction)) {
                    $kept[(int) $transaction->getId()] = true;
                }
            }
        }

        return $kept;
    }

    /**
     * Rattacher ce ticket changerait la ventilation qu'un ticket a deja ecrite sur une operation verifiee, au-dela de la
     * part qu'il y apporte: la ventilation n'est plus celle que donnent les tickets qui la portent (famille d'un article
     * changee depuis), ou plus aucun ticket ne la porte et celui-ci en donne une autre.
     *
     * @param list<array{category: BankCategory, cents: int}> $totals ce que ce ticket apporte, par categorie
     * @param float                                           $amount montant de son paiement
     */
    public function rewritesVerifiedSplit(User $user, BankTransaction $transaction, CourseReceipt $receipt, array $totals, float $amount): bool
    {
        if (!$transaction->isVerified() || $transaction->getReceiptSplit() === null) {
            return false;
        }
        $carrier = ($this->paymentRepository->findForTransaction($user, $transaction, $receipt)[0] ?? null)?->getReceipt();
        if ($carrier !== null) {
            return $this->difference($user, $transaction, $carrier) !== null;
        }
        $before = $this->bankBridge->snapshot($transaction);
        [$bank, $wanted] = [[], []];
        foreach ($before['splits'] !== [] ? $before['splits'] : [['category' => $before['category'], 'amount' => $transaction->getAbsoluteAmount()]] as $row) {
            $bank[(string) $row['category']] = ($bank[(string) $row['category']] ?? 0) + (int) round($row['amount'] * 100);
        }
        foreach ($totals as $share) {
            $wanted[$share['category']->getPublicId()] = $share['cents'];
        }
        ksort($bank);
        ksort($wanted);

        return $bank !== $wanted || abs($transaction->getAbsoluteAmount() - $amount) >= 0.005;
    }

    /**
     * Les operations que porte un ticket et dont la repartition a ete retouchee dans la Banque, avec cette repartition,
     * a garder ou a refaire selon la reponse donnee a l'ecran.
     *
     * @return list<array{id: string, date: \DateTimeInterface, amount: float, parts: list<array{category: string, label: string, amount: float}>, own: bool, shared: bool, leaving: bool, made: bool}>
     */
    public function retouchedSplits(User $user, CourseReceipt $receipt): array
    {
        $found = [];
        foreach ($receipt->getPayments() as $payment) {
            $transaction = $payment->getBankTransaction();
            $split = $transaction !== null ? $this->retouchedSplit($user, $transaction, $receipt) : null;
            if ($split !== null) {
                $found[$split['id']] = $split;
            }
        }

        return array_values($found);
    }

    /**
     * La repartition d'une operation, si elle a ete retouchee dans la Banque depuis qu'un ticket l'a ecrite; sinon
     * null.
     *
     * @return array{id: string, date: \DateTimeInterface, amount: float, parts: list<array{category: string, label: string, amount: float}>, own: bool, shared: bool, leaving: bool, made: bool}|null
     *                                                                                                                                                                     label: vide quand il ne dit que la categorie; own: ce ticket porte l'operation; shared: d'autres tickets la portent; leaving: ce ticket la reecrirait en la quittant; made: ventilee a la main avant tout ticket
     */
    public function retouchedSplit(User $user, BankTransaction $transaction, CourseReceipt $receipt): ?array
    {
        if ($transaction->isArchived() || $transaction->isTransfer() || !$this->bankBridge->isRetouched($transaction)) {
            return null;
        }
        $state = $this->bankBridge->snapshot($transaction);
        $parts = [];
        foreach ($state['splits'] !== [] ? $state['splits'] : [['category' => $state['category'], 'label' => '', 'amount' => $transaction->getAbsoluteAmount()]] as $row) {
            $category = $row['category'] !== null ? $this->bankCategoryRepository->findOneForUserByPublicId($user, $row['category']) : null;
            $name = $category?->getName() ?? 'Sans catégorie';
            $parts[] = ['category' => $name, 'label' => $row['label'] === $name ? '' : (string) $row['label'], 'amount' => (float) $row['amount']];
        }
        $own = false;
        $restores = false;
        foreach ($receipt->getPayments() as $payment) {
            if ($payment->getBankTransaction() === $transaction) {
                $own = true;
                // Quittee, une operation rattachee reprend son etat d'avant: rien n'est perdu si c'est deja le sien.
                $restores = $payment->isAttachedExisting() && $this->bankBridge->differsFrom($transaction, $payment->getPreviousState());
            }
        }
        $shared = $this->paymentRepository->findForTransaction($user, $transaction, $receipt) !== [];

        return [
            'id' => $transaction->getPublicId(), 'date' => $transaction->getDate(), 'amount' => $transaction->getAbsoluteAmount(), 'parts' => $parts,
            'own' => $own, 'shared' => $shared, 'leaving' => $own && ($shared || $restores), 'made' => $transaction->getReceiptSplit() === null,
        ];
    }

    /**
     * Refait la repartition par categorie des operations d'un ticket confirme, d'apres ses lignes.
     *
     * @param array<int, true> $kept operations dont la repartition retouchee est gardee (retouched())
     *
     * @return array{done: int, kept: int} operations refaites, operations gardees
     */
    public function reapplyCategories(User $user, CourseReceipt $receipt, array $kept = []): array
    {
        $count = ['done' => 0, 'kept' => 0];
        foreach ($receipt->getPayments() as $payment) {
            $transaction = $payment->getBankTransaction();
            if ($transaction === null || $transaction->isArchived() || $transaction->isTransfer()) {
                continue;
            }
            if (isset($kept[(int) $transaction->getId()])) {
                ++$count['kept'];
                continue;
            }
            $this->applyCategoriesOf($user, $transaction, $receipt, true);
            // Une operation partagee est refaite par chacun de ses tickets, et sa ventilation d'avant se lit dans la
            // base: sans cet enregistrement, le ticket suivant ajouterait ses lignes a celles qui viennent d'etre
            // ecrites.
            $this->entityManager->flush();
            ++$count['done'];
        }

        return $count;
    }

    /**
     * Repartit un montant (en centimes) entre des categories au prorata de leur poids, sans perdre
     * un centime: les centimes restants vont aux plus gros restes.
     *
     * @param list<array{category: BankCategory, cents: int}> $weights
     * @return list<array{category: BankCategory, cents: int}>
     */
    private function allocate(array $weights, int $cents): array
    {
        $total = array_sum(array_map(static fn (array $weight): int => $weight['cents'], $weights));
        if ($total <= 0 || $cents <= 0) {
            return [];
        }
        $shares = [];
        $given = 0;
        foreach ($weights as $index => $weight) {
            $exact = $cents * $weight['cents'] / $total;
            $shares[$index] = ['category' => $weight['category'], 'cents' => (int) floor($exact), 'rest' => $exact - floor($exact)];
            $given += $shares[$index]['cents'];
        }
        $order = array_keys($shares);
        usort($order, static fn (int $a, int $b): int => $shares[$b]['rest'] <=> $shares[$a]['rest']);
        for ($i = 0; $given < $cents; ++$i, ++$given) {
            ++$shares[$order[$i % count($order)]]['cents'];
        }

        return array_map(static fn (array $share): array => ['category' => $share['category'], 'cents' => $share['cents']], array_values($shares));
    }
}
