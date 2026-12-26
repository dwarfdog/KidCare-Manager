<?php

namespace App\Service\Course;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptPayment;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\BankAttachmentRepository;
use App\Repository\BankCategoryRepository;
use App\Repository\BankTransactionSplitRepository;
use App\Service\BankAuditLogger;
use App\Service\BankEncryptionService;
use App\Service\BankTransactionManager;
use App\Service\BankTransactionSplitManager;
use App\Service\FrenchCount;
use App\Service\FrenchNumber;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ecriture du lien entre un ticket de courses et la Banque (la recherche de l'operation qui correspond a
 * un paiement est dans CourseBankMatcher). Chaque partie du reglement payee depuis un compte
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
    /**
     * Valeur de bank_transaction.receipt_split qui n'est l'empreinte d'aucune repartition: celle de la Banque est
     * gardee.
     */
    private const KEPT_BY_HAND = 'main';

    public const RELEASE_REMOVED = 'removed';
    public const RELEASE_ARCHIVED = 'archived';
    public const RELEASE_DETACHED = 'detached';
    public const RELEASE_KEPT = 'kept';
    /**
     * Operation deja archivee dans la Banque, ou devenue un virement interne: seul son lien avec le ticket est retire.
     */
    public const RELEASE_LEFT = 'left';

    /** Voir takeUnrestoredSplit(). */
    private ?string $unrestoredSplit = null;

    public function __construct(
        private readonly CourseBankMatcher $matcher,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankAuditLogger $auditLogger,
        private readonly BankTransactionSplitRepository $splits,
        private readonly BankTransactionSplitManager $splitManager,
        private readonly BankCategoryRepository $categories,
        private readonly BankTransactionManager $transactionManager,
        private readonly BankAttachmentRepository $attachments,
        private readonly CourseReceiptOperationLabel $labels,
    ) {
    }

    public function createExpense(User $user, CourseReceipt $receipt, BankAccount $account, float $amount, \DateTimeInterface $date, ?CourseStore $store): BankTransaction
    {
        $this->assertPayingAccount($account);

        $transaction = (new BankTransaction())
            ->setUser($user)
            ->setSource(BankTransaction::SOURCE_COURSES)
            ->setMember($account->getDefaultMember());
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
     * est corrige. Ne s'applique qu'a une operation que rien ne fige (voir CourseBankMatcher::isFrozen()).
     *
     * Un libelle ou une date saisis dans la Banque sont gardes: l'operation a ete modifiee sur sa page
     * (BankTransaction::isManuallyEdited()) et la valeur n'est pas celle que le ticket y avait ecrite ($written). Le
     * compte et le montant suivent toujours le ticket. La personne concernee par defaut suit le compte; une autre
     * personne, choisie dans la Banque, reste.
     *
     * @param array{label: string, date: ?\DateTimeInterface, amount: float, account: ?BankAccount}|null $written ce que le ticket y avait ecrit; null a la creation
     * @return array{label?: string, date?: \DateTimeInterface, amount?: float, account?: ?BankAccount} valeurs saisies dans la Banque et differentes de celles du ticket: libelle et date gardes, montant et compte remplaces
     */
    public function updateCreated(BankTransaction $transaction, BankAccount $account, float $amount, \DateTimeInterface $date, ?CourseStore $store, ?array $written = null): array
    {
        $this->assertPayingAccount($account);
        $label = $this->labelOf($store, $date);
        $typed = [];
        if ($written !== null && $transaction->isManuallyEdited()) {
            $current = $this->encryption->decrypt($transaction->getEncryptedLabel());
            if ($current !== $this->labels->written($transaction, $written['label']) && $current !== $label) {
                $typed['label'] = $current;
            }
            if ($this->dateAfter($transaction, $date, $written['date']) !== $date) {
                $typed['date'] = $transaction->getDate();
            }
            if (abs($transaction->getAbsoluteAmount() - $written['amount']) >= 0.005 && abs($transaction->getAbsoluteAmount() - $amount) >= 0.005) {
                $typed['amount'] = $transaction->getAbsoluteAmount();
            }
            if ($transaction->getAccount() !== $written['account'] && $transaction->getAccount() !== $account) {
                $typed['account'] = $transaction->getAccount();
            }
        }

        $previous = $transaction->getAccount();
        if ($previous !== null && $previous !== $account && $transaction->getMember() === $previous->getDefaultMember()) {
            $transaction->setMember($account->getDefaultMember());
        }
        $transaction->setAccount($account)->setSignedAmount($amount, BankTransaction::TYPE_EXPENSE);
        if (!isset($typed['label'])) {
            $this->labels->write($transaction, $label);
        }
        if (!isset($typed['date'])) {
            $transaction->setDate(\DateTime::createFromInterface($date))
                // Un ticket date dans le futur donne une operation prevue: elle passera en reelle a sa date.
                ->setStatus(\DateTimeImmutable::createFromInterface($date)->setTime(0, 0) > new \DateTimeImmutable('today') ? BankTransaction::STATUS_PLANNED : BankTransaction::STATUS_REAL);
        }

        return $typed;
    }

    /**
     * Date que portera une operation creee par le ticket: celle du ticket, sauf quand une autre a ete saisie dans la
     * Banque.
     */
    public function dateAfter(BankTransaction $transaction, \DateTimeInterface $date, ?\DateTimeInterface $written): \DateTimeInterface
    {
        $day = $transaction->getDate()->format('Y-m-d');

        return $transaction->isManuallyEdited() && $day !== $written?->format('Y-m-d') && $day !== $date->format('Y-m-d') ? $transaction->getDate() : $date;
    }

    /** Libelle que porte dans la Banque l'operation creee par un ticket de ce magasin. */
    public function labelOf(?CourseStore $store, ?\DateTimeInterface $date): string
    {
        return $this->labels->of($store, $date);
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

        if (count($shares) === 1) {
            $transaction->setCategory($shares[0]['category'])->setReceiptSplit(self::fingerprint($shares[0]['category']->getId(), []));
            foreach ($this->splits->findForTransaction($transaction) as $split) {
                $this->entityManager->remove($split);
            }

            return;
        }

        // La ventilation d'abord: elle seule peut etre refusee (categorie archivee dans la Banque), et elle
        // l'est avant d'avoir rien change. La categorie de l'operation n'est posee qu'ensuite: une
        // repartition refusee laisse l'operation exactement comme elle etait.
        $this->splitManager->replace($user, $transaction, array_map(static fn (array $share): array => [
            'label' => $share['category']->getName(),
            'amount' => $share['amount'],
            'category' => $share['category']->getPublicId(),
        ], $shares));
        $transaction->setCategory($shares[0]['category'])->setReceiptSplit(self::fingerprint(
            $shares[0]['category']->getId(),
            array_map(static fn (array $share): array => ['category' => $share['category']->getId(), 'amount' => $share['amount'], 'label' => $share['category']->getName()], $shares),
        ));
    }

    /**
     * La repartition faite a la main reste, alors qu'un ticket porte maintenant l'operation: elle reste reconnue comme
     * telle.
     */
    public function markKept(BankTransaction $transaction): void
    {
        if ($transaction->getReceiptSplit() === null) {
            $transaction->setReceiptSplit(self::KEPT_BY_HAND);
        }
    }

    /**
     * La categorie ou la ventilation de l'operation n'est plus celle qu'un ticket y a ecrite: elle a ete retouchee dans
     * la Banque (fiche de l'operation, ventilation, classement par lot). A demander avant de reecrire: les lignes sont
     * lues dans la base. Une ventilation qu'aucun ticket n'a ecrite a ete faite a la main dans la Banque: elle compte
     * aussi. Une simple categorie, sans ticket, ne compte pas: rien ne dit si elle vient d'une saisie manuelle ou d'une
     * regle de classement.
     */
    public function isRetouched(BankTransaction $transaction): bool
    {
        $written = $transaction->getReceiptSplit();
        if ($written === null) {
            return $this->splits->findForTransaction($transaction) !== [];
        }
        $renamed = false;
        $rows = [];
        foreach ($this->splits->findForTransaction($transaction) as $split) {
            $label = $this->encryption->decrypt($split->getEncryptedLabel());
            $renamed = $renamed || $label !== (string) $split->getCategory()?->getName();
            $rows[] = ['category' => $split->getCategory()?->getId(), 'amount' => abs($split->getAmount()), 'label' => $label];
        }
        $now = self::fingerprint($transaction->getCategory()?->getId(), $rows);

        // Empreinte sans les libelles, tant que Version20261224030000 n'est pas passee (ancienne sauvegarde): un ticket
        // nomme chaque ligne comme sa categorie.
        return strlen($written) === 40 ? substr($now, 0, 40) !== $written || $renamed : $now !== $written;
    }

    /**
     * Empreinte d'une repartition: « categorie principale | categorie:centimes… », puis celle des libelles. La premiere
     * partie est calculee de la meme facon par la migration Version20261223210000.
     *
     * @param list<array{category: ?int, amount: float, label: string}> $rows
     */
    private static function fingerprint(?int $category, array $rows): string
    {
        $parts = array_map(static fn (array $row): string => (int) $row['category'] . ':' . (int) round($row['amount'] * 100), $rows);
        $labels = array_map(static fn (array $row): string => (int) $row['category'] . ':' . $row['label'], $rows);
        sort($parts);
        sort($labels);

        return sha1((int) $category . '|' . implode(',', $parts)) . ':' . sha1(implode("\n", $labels));
    }

    /**
     * Etat de la categorie et de la ventilation d'une operation, pour le lui rendre plus tard.
     *
     * @return array{category: ?string, splits: list<array{label: string, amount: float, category: ?string}>, written?: string} written: empreinte de la ventilation, quand un ticket deja parti l'avait ecrite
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

        $written = $transaction->getReceiptSplit();

        return ['category' => $transaction->getCategory()?->getPublicId(), 'splits' => $splits]
            + ($splits !== [] && $written !== null && $written !== self::KEPT_BY_HAND ? ['written' => $written] : []);
    }

    /**
     * Rendre cet etat a l'operation changerait sa categorie ou sa ventilation d'aujourd'hui (l'empreinte ne compte
     * pas).
     *
     * @param array<string, mixed>|null $state
     */
    public function differsFrom(BankTransaction $transaction, ?array $state): bool
    {
        return array_diff_key($this->snapshot($transaction), ['written' => true]) != array_diff_key($state ?? [], ['written' => true]);
    }

    /**
     * Ce qu'une operation creee par un ticket a recu dans la Banque depuis, a nommer dans un message. Une operation qui
     * porte l'un de ces ajouts est archivee, jamais supprimee.
     *
     * @return list<string>
     */
    public function additions(BankTransaction $transaction): array
    {
        $files = $this->attachments->countAllForTransaction($transaction);

        return array_values(array_filter([
            $files > 0 ? FrenchCount::format('%d pièce(s) jointe(s)', $files) : null,
            $this->isRetouched($transaction) ? 'sa répartition par catégorie' : null,
            $transaction->getMember() !== null && $transaction->getMember() !== $transaction->getAccount()?->getDefaultMember() ? 'la personne concernée' : null,
            $transaction->getAnticipatedCharge() !== null ? 'son rattachement à une charge anticipée' : null,
            $transaction->isExceptional() ? 'la marque « Opération exceptionnelle »' : null,
            $transaction->isManuallyEdited() ? 'une modification faite sur sa page' : null,
        ]));
    }

    /**
     * Libere l'operation d'un paiement (ticket archive, ou paiement retire a la correction):
     *  - operation rattachee: elle retrouve sa categorie et sa ventilation d'avant, et reste dans la Banque;
     *  - operation deja archivee, ou devenue un virement interne: elle ne change pas;
     *  - operation creee par le ticket et figee (verifiee ou reconnue dans un releve): elle reste dans
     *    la Banque telle quelle;
     *  - operation creee par le ticket, ticket archive ($archiveCreated): elle est archivee dans la
     *    Banque, ou elle ne compte plus mais reste consultable;
     *  - operation creee par le ticket, paiement retire a la correction: elle est supprimee, ou archivee
     *    quand elle porte un ajout fait dans la Banque (voir additions()).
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
        // Creee par le ticket puis completee dans la Banque: archivee avec ses ajouts, jamais supprimee avec eux.
        $archiveCreated = $archiveCreated || (!$payment->isAttachedExisting() && $this->additions($transaction) !== []);
        // Plus aucun ticket ne la porte. Restee ventilee par le ticket (gardee ou archivee dans la Banque), elle garde
        // son empreinte: sans elle, cette ventilation passerait pour faite a la main. restore() ecrit celle de l'etat
        // rendu.
        if ($transaction->getReceiptSplit() === self::KEPT_BY_HAND || $this->splits->findForTransaction($transaction) === []) {
            $transaction->setReceiptSplit(null);
        }

        if ($transaction->isArchived() || $transaction->isTransfer()) {
            $this->auditLogger->record($user, 'bank.courses.detach_receipt', 'bank_transaction', $transaction->getPublicId(), ['receipt' => $payment->getReceipt()?->getPublicId()]);

            return self::RELEASE_LEFT;
        }
        if ($payment->isAttachedExisting()) {
            $this->restore($user, $transaction, $payment->getPreviousState());
            $this->auditLogger->record($user, 'bank.courses.detach_receipt', 'bank_transaction', $transaction->getPublicId(), ['receipt' => $payment->getReceipt()?->getPublicId()]);

            return self::RELEASE_DETACHED;
        }
        if ($this->matcher->isFrozen($transaction)) {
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
     * Retire a une operation rattachee le paiement d'un ticket sans lui rendre son etat d'avant: d'autres tickets la
     * portent encore (ils le lui rendront), ou sa repartition retouchee dans la Banque est gardee. Sa ventilation n'est
     * pas touchee ici; quand elle va etre refaite ($keepSplit faux), l'operation reprend d'abord sa categorie d'avant,
     * celle de ce que plus aucun ticket ne porte.
     */
    public function detach(User $user, CourseReceiptPayment $payment, bool $keepSplit): string
    {
        $transaction = $payment->getBankTransaction();
        $payment->setBankTransaction(null);
        if ($transaction !== null && !$keepSplit && !$transaction->isArchived() && !$transaction->isTransfer()) {
            $categoryId = $payment->getPreviousState()['category'] ?? null;
            $transaction->setCategory(is_string($categoryId) ? $this->categories->findOneForUserByPublicId($user, $categoryId) : null);
        }
        $this->auditLogger->record($user, 'bank.courses.detach_receipt', 'bank_transaction', (string) $transaction?->getPublicId(), ['receipt' => $payment->getReceipt()?->getPublicId()]);

        return self::RELEASE_DETACHED;
    }

    /**
     * Le ticket qui avait cree l'operation la quitte, mais un autre ticket la porte encore: elle reste dans la Banque
     * et devient celle de cet autre ticket (comme s'il l'avait creee), pour qu'elle ne survive pas au dernier ticket.
     */
    public function handOver(User $user, CourseReceiptPayment $payment, CourseReceiptPayment $heir): string
    {
        $transaction = $payment->getBankTransaction();
        $payment->setBankTransaction(null);
        $heir->setAttachedExisting(false)->setPreviousState(null);
        $this->auditLogger->record($user, 'bank.courses.hand_over_receipt_transaction', 'bank_transaction', (string) $transaction?->getPublicId(), [
            'receipt' => $payment->getReceipt()?->getPublicId(),
            'to' => $heir->getReceipt()?->getPublicId(),
        ]);

        return self::RELEASE_DETACHED;
    }

    /**
     * La ventilation d'avant que la derniere liberation n'a pas pu rendre, en une phrase qui dit pourquoi et la donne en
     * entier; null quand rien n'est perdu. Lue une fois.
     */
    public function takeUnrestoredSplit(): ?string
    {
        [$lost, $this->unrestoredSplit] = [$this->unrestoredSplit, null];

        return $lost;
    }

    /**
     * @param list<array{label: string, amount: float, name: string}> $rows
     */
    private function noteUnrestoredSplit(string $why, array $rows): void
    {
        $this->unrestoredSplit = sprintf('Sa répartition d\'avant n\'a pas été rétablie, car %s. Elle était : %s. Vous pouvez la saisir de nouveau sur la page de l\'opération.', $why, implode(', ', array_map(
            static fn (array $row): string => sprintf('%s%s (%s)', $row['label'] !== '' && $row['label'] !== $row['name'] ? '« ' . $row['label'] . ' » ' : '', FrenchNumber::money($row['amount']), $row['name']),
            $rows,
        )));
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
        $transaction->setCategory($categoryId !== null ? $this->categories->findOneForUserByPublicId($user, $categoryId) : null)->setReceiptSplit(null);

        $rows = $said = [];
        $why = null;
        foreach (is_array($state['splits'] ?? null) ? $state['splits'] : [] as $row) {
            $category = is_array($row) && is_string($row['category'] ?? null) ? $this->categories->findOneForUserByPublicId($user, $row['category']) : null;
            $said[] = ['label' => (string) ($row['label'] ?? ''), 'amount' => (float) ($row['amount'] ?? 0), 'name' => $category?->getName() ?? 'catégorie supprimée'];
            // Une categorie archivee ou supprimee depuis ne peut plus porter de ligne: la ventilation
            // d'avant n'est alors pas retablie, l'operation garde sa categorie principale.
            if ($category === null || $category->isArchived()) {
                $why ??= $category === null ? 'une de ses catégories n\'existe plus' : sprintf('la catégorie « %s » est archivée', $category->getName());
                continue;
            }
            $rows[] = ['label' => (string) ($row['label'] ?? ''), 'amount' => (float) ($row['amount'] ?? 0), 'category' => $category->getPublicId()];
        }
        if ($why === null && count($rows) >= 2) {
            try {
                // replace() retire lui-meme les lignes du ticket avant d'ecrire celles d'avant.
                $this->splitManager->replace($user, $transaction, $rows);
                // Ventilation d'un ticket parti avant celui-ci: elle reste reconnue comme la sienne.
                $transaction->setReceiptSplit(is_string($state['written'] ?? null) ? $state['written'] : null);

                return;
            } catch (\InvalidArgumentException|\DomainException) {
                // Le montant de l'operation a change depuis: la ventilation d'avant ne tombe plus juste.
                $why = sprintf('le montant de l\'opération a changé (%s aujourd\'hui, %s répartis)', FrenchNumber::money($transaction->getAbsoluteAmount()), FrenchNumber::money(array_sum(array_column($said, 'amount'))));
            }
        }
        if ($why !== null) {
            $this->noteUnrestoredSplit($why, $said);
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
