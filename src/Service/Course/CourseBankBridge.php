<?php

namespace App\Service\Course;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptPayment;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Model\CourseParsedPayment;
use App\Repository\BankAccountRepository;
use App\Repository\BankCategoryRepository;
use App\Repository\BankTransactionRepository;
use App\Repository\BankTransactionSplitRepository;
use App\Repository\CourseReceiptPaymentRepository;
use App\Repository\CourseReceiptRepository;
use App\Service\BankAuditLogger;
use App\Service\BankEncryptionService;
use App\Service\BankTransactionManager;
use App\Service\BankTransactionSplitManager;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Lien entre un ticket de courses et la Banque. Chaque partie du reglement payee depuis un compte
 * porte une operation: soit une operation deja presente (ligne venue de la banque, saisie a la main)
 * a laquelle le ticket est rattache, soit une operation creee par le ticket.
 *
 * Une operation rattachee garde son montant, sa date et son libelle: seule sa repartition par
 * categorie est remplacee par celle du ticket, et lui est rendue si le ticket est detache.
 *
 * Une operation peut porter plusieurs tickets (deux commandes reglees en une fois): chacun y porte le
 * montant de son paiement, dans la limite de ce qu'il reste a porter.
 */
final class CourseBankBridge
{
    /** Une operation est proposee de 2 jours avant a 10 jours apres la date du ticket. */
    public const WINDOW_BEFORE_DAYS = 2;
    public const WINDOW_AFTER_DAYS = 10;

    /** Au-dela, les operations du meme montant restent visibles sur cette etendue, sans etre proposees. */
    public const WIDE_WINDOW_DAYS = 120;

    public const RELEASE_REMOVED = 'removed';
    public const RELEASE_ARCHIVED = 'archived';
    public const RELEASE_DETACHED = 'detached';
    public const RELEASE_KEPT = 'kept';

    public function __construct(
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankAuditLogger $auditLogger,
        private readonly BankTransactionRepository $transactions,
        private readonly BankAccountRepository $accounts,
        private readonly CourseReceiptRepository $receipts,
        private readonly BankTransactionSplitRepository $splits,
        private readonly BankTransactionSplitManager $splitManager,
        private readonly BankCategoryRepository $categories,
        private readonly CourseReceiptPaymentRepository $payments,
        private readonly BankTransactionManager $transactionManager,
    ) {
    }

    /**
     * Operations qui peuvent porter ce paiement: des depenses du meme montant, qu'aucun autre ticket ne
     * porte deja, sur le compte donne ou, sans compte, sur tous les comptes de l'utilisateur (hors
     * prets). Les operations dans la fenetre de dates sont "proposees"; celle que le ticket porte deja
     * est "courante".
     *
     * Une operation deja portee en partie par d'autres tickets compte pour ce qu'il lui reste: celle de
     * 14,36 euros dont 13,28 sont deja pris peut porter un ticket de 1,08 ("shared" est alors vrai).
     *
     * $keep designe l'operation que ce paiement porte deja: elle reste proposee, en tete, meme quand le
     * montant du paiement a change depuis ("difference" dit alors de combien). Sans cela, corriger le
     * total d'un ticket confirme faisait detacher ou supprimer son operation au profit d'une nouvelle.
     * "editable" est vrai quand le ticket a cree cette operation et que rien ne la fige: elle prendra
     * le nouveau montant a l'enregistrement.
     *
     * @return list<array{transaction: BankTransaction, proposed: bool, current: bool, gap: int, shared: bool, difference: float, editable: bool}>
     */
    public function candidates(User $user, ?BankAccount $account, float $amount, \DateTimeInterface $date, ?CourseReceipt $receipt = null, ?string $keep = null): array
    {
        if ($amount < 0.005 || ($account !== null && $account->getUser() !== $user)) {
            return [];
        }
        $day = \DateTimeImmutable::createFromInterface($date)->setTime(0, 0);
        $current = $this->currentOf($receipt);
        $carried = $this->payments->carriedAmounts($user, $receipt);

        $found = [];
        $listed = [];
        foreach ($this->around($user, $account, $day, self::WIDE_WINDOW_DAYS) as $transaction) {
            $taken = $carried[$transaction->getId()] ?? 0.0;
            if (abs($transaction->getAbsoluteAmount() - $taken - $amount) >= 0.005) {
                continue;
            }
            $gap = $this->gap($day, $transaction);
            $listed[$transaction->getId()] = true;
            $found[] = [
                'transaction' => $transaction,
                'proposed' => $gap >= -self::WINDOW_BEFORE_DAYS && $gap <= self::WINDOW_AFTER_DAYS,
                'current' => isset($current[$transaction->getId()]),
                'gap' => $gap,
                'shared' => $taken >= 0.005,
                'difference' => 0.0,
                'editable' => false,
            ];
        }
        foreach ($keep !== null && $receipt !== null ? $receipt->getPayments() : [] as $payment) {
            $transaction = $payment->getBankTransaction();
            if ($transaction === null || $transaction->getPublicId() !== $keep || isset($listed[$transaction->getId()]) || $transaction->isArchived()
                || ($account !== null && $transaction->getAccount() !== $account)) {
                continue;
            }
            $taken = $carried[$transaction->getId()] ?? 0.0;
            $gap = $this->gap($day, $transaction);
            $found[] = [
                'transaction' => $transaction,
                'proposed' => $gap >= -self::WINDOW_BEFORE_DAYS && $gap <= self::WINDOW_AFTER_DAYS,
                'current' => true,
                'gap' => $gap,
                'shared' => $taken >= 0.005,
                'difference' => round($transaction->getAbsoluteAmount() - $taken - $amount, 2),
                'editable' => !$payment->isAttachedExisting() && !$this->isFrozen($transaction),
            ];
            break;
        }
        usort($found, static fn (array $a, array $b): int => [$b['current'], $b['proposed'], abs($a['gap'])] <=> [$a['current'], $a['proposed'], abs($b['gap'])]);

        return $found;
    }

    /**
     * Seconde possibilite, quand aucune operation n'a le montant du ticket: une operation reglee en une
     * fois pour plusieurs tickets. Sont rendues les operations de la fenetre de dates dont le reste a
     * porter est egal au montant du ticket plus celui d'un ou plusieurs des tickets donnes.
     *
     * @param list<array{receipt: CourseReceipt, amount: float}> $partners tickets qui peuvent partager l'operation, avec le montant qu'ils y porteraient
     * @return list<array{transaction: BankTransaction, partners: list<CourseReceipt>, gap: int}> une entree par combinaison qui tombe juste
     */
    public function sharedCandidates(User $user, float $amount, \DateTimeInterface $date, ?CourseReceipt $receipt, array $partners): array
    {
        // Garde-fou technique: au-dela, le nombre de combinaisons a essayer n'est plus raisonnable.
        if ($amount < 0.005 || $partners === [] || count($partners) > 14) {
            return [];
        }
        $day = \DateTimeImmutable::createFromInterface($date)->setTime(0, 0);
        $carried = $this->payments->carriedAmounts($user, $receipt);
        $cents = array_map(static fn (array $partner): int => (int) round($partner['amount'] * 100), $partners);

        $found = [];
        foreach ($this->around($user, null, $day, self::WINDOW_AFTER_DAYS) as $transaction) {
            $gap = $this->gap($day, $transaction);
            $missing = (int) round(($transaction->getAbsoluteAmount() - ($carried[$transaction->getId()] ?? 0.0) - $amount) * 100);
            if ($gap < -self::WINDOW_BEFORE_DAYS || $gap > self::WINDOW_AFTER_DAYS || $missing <= 0) {
                continue;
            }
            foreach ($this->subsets($cents, $missing) as $subset) {
                $found[] = ['transaction' => $transaction, 'partners' => array_map(static fn (int $index): CourseReceipt => $partners[$index]['receipt'], $subset), 'gap' => $gap];
            }
        }
        usort($found, static fn (array $a, array $b): int => abs($a['gap']) <=> abs($b['gap']));

        return $found;
    }

    /**
     * Tickets a relire qui peuvent partager une operation avec celui-ci: meme enseigne, un jour d'ecart
     * au plus, et eux-memes lus juste (total lu, lignes qui y tombent), avec le montant qu'ils porteraient.
     *
     * @param \DateTimeInterface|null $date date d'achat a retenir quand elle vient d'etre saisie
     * @return list<array{receipt: CourseReceipt, amount: float}>
     */
    public function sharingPartners(User $user, CourseReceipt $receipt, ?\DateTimeInterface $date = null): array
    {
        $partners = [];
        foreach ($this->receipts->findSharingPartners($user, $receipt, $date) as $other) {
            $total = $other->getDetectedTotal();
            $amount = $this->bankAmount($other);
            if ($total !== null && $total >= 0.005 && $other->getLines()->count() > 0 && abs($other->getLinesPaidSum() - $total) < 0.005 && $amount >= 0.005) {
                $partners[] = ['receipt' => $other, 'amount' => $amount];
            }
        }

        return $partners;
    }

    /**
     * Tickets qui portent deja, en entier, une operation du montant cherche autour de cette date: le
     * ticket qui la cherche est alors sans doute leur doublon (facture numerique et ticket scanne).
     *
     * @return list<array{transaction: BankTransaction, receipts: list<CourseReceipt>}>
     */
    public function takenBy(User $user, float $amount, \DateTimeInterface $date, ?CourseReceipt $receipt = null): array
    {
        if ($amount < 0.005) {
            return [];
        }
        $day = \DateTimeImmutable::createFromInterface($date)->setTime(0, 0);
        $carried = $this->payments->carriedAmounts($user, $receipt);
        $found = [];
        foreach ($this->around($user, null, $day, self::WINDOW_AFTER_DAYS) as $transaction) {
            $gap = $this->gap($day, $transaction);
            $taken = $carried[$transaction->getId()] ?? 0.0;
            if ($gap < -self::WINDOW_BEFORE_DAYS || $gap > self::WINDOW_AFTER_DAYS || abs($transaction->getAbsoluteAmount() - $amount) >= 0.005 || $taken < $amount - 0.005) {
                continue;
            }
            $receipts = [];
            foreach ($this->payments->findForTransaction($user, $transaction, $receipt) as $payment) {
                if ($payment->getReceipt() !== null) {
                    $receipts[] = $payment->getReceipt();
                }
            }
            $found[] = ['transaction' => $transaction, 'receipts' => $receipts];
        }

        return $found;
    }

    /** Ce qu'une operation peut encore porter, une fois deduit ce que d'autres tickets y portent deja. */
    public function remaining(User $user, BankTransaction $transaction, ?CourseReceipt $receipt = null): float
    {
        $carried = 0.0;
        foreach ($this->payments->findForTransaction($user, $transaction, $receipt) as $payment) {
            $carried += $payment->getAmount();
        }

        return round($transaction->getAbsoluteAmount() - $carried, 2);
    }

    /**
     * Montant qu'un ticket a relire porterait dans la Banque d'apres ce qui a ete lu: ses paiements par
     * carte (ou d'un moyen non reconnu), sinon son total quand aucun paiement n'a ete lu.
     */
    public function bankAmount(CourseReceipt $receipt): float
    {
        $payments = $receipt->getDetectedPayments();
        if ($payments === []) {
            return $receipt->getTotalAmount();
        }
        $amount = 0.0;
        foreach ($payments as $payment) {
            if (in_array($payment['kind'] ?? '', [CourseParsedPayment::KIND_CARD, CourseParsedPayment::KIND_OTHER], true)) {
                $amount += (float) $payment['amount'];
            }
        }

        return round($amount, 2);
    }

    /**
     * Sous-ensembles (par leurs indices) dont la somme fait exactement la cible, en centimes.
     *
     * @param list<int> $values
     * @return list<list<int>>
     */
    private function subsets(array $values, int $target, int $from = 0): array
    {
        $found = [];
        for ($index = $from, $count = count($values); $index < $count; ++$index) {
            if ($values[$index] <= 0 || $values[$index] > $target) {
                continue;
            }
            if ($values[$index] === $target) {
                $found[] = [$index];
                continue;
            }
            foreach ($this->subsets($values, $target - $values[$index], $index + 1) as $rest) {
                $found[] = [$index, ...$rest];
            }
        }

        return $found;
    }

    /**
     * Pistes quand aucune operation n'a exactement le montant: les depenses de la fenetre de dates dont
     * le montant est proche (2 euros ou 5 % au plus quand le libelle porte l'enseigne, 1 euro sinon). Le
     * montant lu sur le ticket est alors peut-etre faux, ou l'operation regroupe plusieurs tickets.
     *
     * @param string[] $words mots a chercher dans le libelle de l'operation
     * @return list<array{transaction: BankTransaction, difference: float, named: bool, gap: int}>
     */
    public function nearMisses(User $user, float $amount, \DateTimeInterface $date, ?CourseReceipt $receipt = null, array $words = []): array
    {
        if ($amount < 0.005) {
            return [];
        }
        $day = \DateTimeImmutable::createFromInterface($date)->setTime(0, 0);
        $taken = $this->payments->carriedAmounts($user, $receipt);
        $tolerance = max(2.0, $amount * 0.05);
        $words = array_values(array_filter(array_map(static fn (string $word): string => mb_strtolower(trim($word)), $words), static fn (string $word): bool => mb_strlen($word) >= 3));

        $found = [];
        foreach ($this->around($user, null, $day, self::WINDOW_AFTER_DAYS) as $transaction) {
            $difference = round($transaction->getAbsoluteAmount() - $amount, 2);
            $gap = $this->gap($day, $transaction);
            if (abs($difference) < 0.005 || abs($difference) > $tolerance || isset($taken[$transaction->getId()]) || $gap < -self::WINDOW_BEFORE_DAYS || $gap > self::WINDOW_AFTER_DAYS) {
                continue;
            }
            $label = mb_strtolower($this->label($transaction));
            $named = false;
            foreach ($words as $word) {
                $named = $named || str_contains($label, $word);
            }
            // Sans le nom de l'enseigne dans le libelle, seul un ecart d'un euro au plus merite d'etre montre.
            if (!$named && abs($difference) > 1.0) {
                continue;
            }
            $found[] = ['transaction' => $transaction, 'difference' => $difference, 'named' => $named, 'gap' => $gap];
        }
        usort($found, static fn (array $a, array $b): int => [$b['named'], abs($a['difference']), abs($a['gap'])] <=> [$a['named'], abs($b['difference']), abs($b['gap'])]);

        return array_slice($found, 0, 3);
    }

    /** Date de la plus ancienne operation reelle de l'utilisateur: avant elle, la Banque ne sait rien. */
    public function firstOperationDate(User $user): ?\DateTimeImmutable
    {
        return $this->transactions->firstRealDate($user);
    }

    /**
     * Depenses non archivees autour d'une date, sur un compte ou sur tous les comptes hors prets.
     *
     * @return list<BankTransaction>
     */
    private function around(User $user, ?BankAccount $account, \DateTimeImmutable $day, int $days): array
    {
        $accounts = $account !== null ? [$account] : array_values(array_filter($this->accounts->findActiveForUser($user), static fn (BankAccount $candidate): bool => !$candidate->isLoan()));
        $found = [];
        foreach ($accounts as $candidate) {
            foreach ($this->transactions->findAroundForAccount($candidate, $day->modify('-' . $days . ' days'), $day->modify('+' . $days . ' days')) as $transaction) {
                if ($this->canCarry($transaction)) {
                    $found[] = $transaction;
                }
            }
        }

        return $found;
    }

    private function gap(\DateTimeImmutable $day, BankTransaction $transaction): int
    {
        return (int) $day->diff(\DateTimeImmutable::createFromInterface($transaction->getDate())->setTime(0, 0))->format('%r%a');
    }

    /** @return array<int, bool> identifiants des operations que le ticket porte deja */
    private function currentOf(?CourseReceipt $receipt): array
    {
        $current = [];
        foreach ($receipt?->getPayments() ?? [] as $payment) {
            if ($payment->getBankTransaction()?->getId() !== null) {
                $current[$payment->getBankTransaction()->getId()] = true;
            }
        }

        return $current;
    }

    /** Une depense non archivee, qui n'est pas un virement entre comptes. */
    public function canCarry(BankTransaction $transaction): bool
    {
        return !$transaction->isArchived() && !$transaction->isTransfer() && $transaction->getAmount() < 0;
    }

    public function label(BankTransaction $transaction): string
    {
        return $this->encryption->decrypt($transaction->getEncryptedLabel());
    }

    public function createExpense(User $user, CourseReceipt $receipt, BankAccount $account, float $amount, \DateTimeInterface $date, ?CourseStore $store): BankTransaction
    {
        $this->assertPayingAccount($account);

        $transaction = (new BankTransaction())
            ->setUser($user)
            ->setSource(BankTransaction::SOURCE_COURSES);
        $this->entityManager->persist($transaction);
        $this->updateCreated($transaction, $account, $amount, $date, $store);
        $this->auditLogger->record($user, 'bank.courses.create_receipt_transaction', 'bank_transaction', $transaction->getPublicId(), [
            'receipt' => $receipt->getPublicId(),
            'amount' => $amount,
        ]);

        return $transaction;
    }

    /**
     * Met a jour une operation creee par le ticket (compte, montant, date, libelle) quand le ticket
     * est corrige. Ne s'applique qu'a une operation que rien ne fige (voir isFrozen()).
     */
    public function updateCreated(BankTransaction $transaction, BankAccount $account, float $amount, \DateTimeInterface $date, ?CourseStore $store): void
    {
        $this->assertPayingAccount($account);
        $storeLabel = $store !== null ? $this->encryption->decrypt($store->getEncryptedName()) : '';
        $label = sprintf('Courses - %s', $storeLabel !== '' ? $storeLabel : $date->format('d/m/Y'));

        $transaction
            ->setAccount($account)
            ->setDate(\DateTime::createFromInterface($date))
            ->setEncryptedLabel($this->encryption->encrypt($label) ?? '')
            ->setSignedAmount($amount, BankTransaction::TYPE_EXPENSE)
            // Un ticket date dans le futur donne une operation prevue: elle passera en reelle a sa date.
            ->setStatus(\DateTimeImmutable::createFromInterface($date)->setTime(0, 0) > new \DateTimeImmutable('today') ? BankTransaction::STATUS_PLANNED : BankTransaction::STATUS_REAL);
    }

    /**
     * Une operation verifiee, ou deja reconnue dans un releve de la banque, ne change plus de montant,
     * de date ni de compte, et n'est jamais supprimee par un ticket.
     */
    public function isFrozen(BankTransaction $transaction): bool
    {
        return $transaction->isVerified() || $transaction->getImportHash() !== null;
    }

    /**
     * Ecrit la repartition par categorie d'un paiement sur son operation.
     *
     * @param list<array{category: BankCategory, amount: float}> $shares montants positifs, somme = montant de l'operation
     */
    public function applyCategories(User $user, BankTransaction $transaction, array $shares): void
    {
        $shares = array_values(array_filter($shares, static fn (array $share): bool => $share['amount'] >= 0.005));
        if ($shares === []) {
            return;
        }
        usort($shares, static fn (array $a, array $b): int => $b['amount'] <=> $a['amount']);
        $transaction->setCategory($shares[0]['category']);

        if (count($shares) === 1) {
            foreach ($this->splits->findForTransaction($transaction) as $split) {
                $this->entityManager->remove($split);
            }

            return;
        }

        $this->splitManager->replace($user, $transaction, array_map(static fn (array $share): array => [
            'label' => $share['category']->getName(),
            'amount' => $share['amount'],
            'category' => $share['category']->getPublicId(),
        ], $shares));
    }

    /**
     * Etat de la categorie et de la ventilation d'une operation, pour le lui rendre plus tard.
     *
     * @return array{category: ?string, splits: list<array{label: string, amount: float, category: ?string}>}
     */
    public function snapshot(BankTransaction $transaction): array
    {
        $splits = [];
        foreach ($this->splits->findForTransaction($transaction) as $split) {
            $splits[] = [
                'label' => $this->encryption->decrypt($split->getEncryptedLabel()),
                'amount' => abs($split->getAmount()),
                'category' => $split->getCategory()?->getPublicId(),
            ];
        }

        return ['category' => $transaction->getCategory()?->getPublicId(), 'splits' => $splits];
    }

    /**
     * Libere l'operation d'un paiement (ticket archive, ou paiement retire a la correction):
     *  - operation rattachee: elle retrouve sa categorie et sa ventilation d'avant, et reste dans la Banque;
     *  - operation creee par le ticket et figee (verifiee ou reconnue dans un releve): elle reste dans
     *    la Banque telle quelle;
     *  - operation creee par le ticket, ticket archive ($archiveCreated): elle est archivee dans la
     *    Banque, ou elle ne compte plus mais reste consultable (decision du 03/12/2026);
     *  - operation creee par le ticket, paiement retire a la correction: elle est supprimee.
     *
     * @return self::RELEASE_*|null null quand le paiement ne portait pas d'operation
     */
    public function release(User $user, CourseReceiptPayment $payment, bool $archiveCreated = false): ?string
    {
        $transaction = $payment->getBankTransaction();
        $payment->setBankTransaction(null);
        if ($transaction === null) {
            return null;
        }

        if ($payment->isAttachedExisting()) {
            $this->restore($user, $transaction, $payment->getPreviousState());
            $this->auditLogger->record($user, 'bank.courses.detach_receipt', 'bank_transaction', $transaction->getPublicId(), ['receipt' => $payment->getReceipt()?->getPublicId()]);

            return self::RELEASE_DETACHED;
        }
        if ($this->isFrozen($transaction) || $transaction->isArchived()) {
            return self::RELEASE_KEPT;
        }
        if ($archiveCreated) {
            $this->transactionManager->archive($user, $transaction);
            $this->auditLogger->record($user, 'bank.courses.archive_receipt_transaction', 'bank_transaction', $transaction->getPublicId(), ['receipt' => $payment->getReceipt()?->getPublicId()]);

            return self::RELEASE_ARCHIVED;
        }

        $this->auditLogger->record($user, 'bank.courses.remove_receipt_transaction', 'bank_transaction', $transaction->getPublicId(), ['receipt' => $payment->getReceipt()?->getPublicId()]);
        foreach ($this->splits->findForTransaction($transaction) as $split) {
            $this->entityManager->remove($split);
        }
        $this->entityManager->remove($transaction);

        return self::RELEASE_REMOVED;
    }

    /**
     * @param array<string, mixed>|null $state
     */
    private function restore(User $user, BankTransaction $transaction, ?array $state): void
    {
        if ($transaction->isArchived()) {
            return;
        }
        $categoryId = is_string($state['category'] ?? null) ? $state['category'] : null;
        $transaction->setCategory($categoryId !== null ? $this->categories->findOneForUserByPublicId($user, $categoryId) : null);

        $rows = [];
        foreach (is_array($state['splits'] ?? null) ? $state['splits'] : [] as $row) {
            $category = is_array($row) && is_string($row['category'] ?? null) ? $this->categories->findOneForUserByPublicId($user, $row['category']) : null;
            // Une categorie archivee ou supprimee depuis ne peut plus porter de ligne: la ventilation
            // d'avant n'est alors pas retablie, l'operation garde sa categorie principale.
            if ($category === null || $category->isArchived()) {
                $rows = [];
                break;
            }
            $rows[] = ['label' => (string) ($row['label'] ?? ''), 'amount' => (float) ($row['amount'] ?? 0), 'category' => $category->getPublicId()];
        }
        if (count($rows) >= 2) {
            try {
                // replace() retire lui-meme les lignes du ticket avant d'ecrire celles d'avant.
                $this->splitManager->replace($user, $transaction, $rows);

                return;
            } catch (\InvalidArgumentException|\DomainException) {
                // Le montant de l'operation a change depuis: la ventilation d'avant ne tombe plus juste.
            }
        }
        foreach ($this->splits->findForTransaction($transaction) as $split) {
            $this->entityManager->remove($split);
        }
    }

    private function assertPayingAccount(BankAccount $account): void
    {
        if ($account->isLoan() || $account->isArchived()) {
            throw new \InvalidArgumentException('Un ticket ne peut être payé que par un compte actif qui n\'est pas un prêt.');
        }
    }
}
