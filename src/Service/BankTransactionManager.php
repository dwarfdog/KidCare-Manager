<?php

namespace App\Service;

use App\Entity\BankCategory;
use App\Entity\BankHouseholdMember;
use App\Entity\BankRecurringRule;
use App\Entity\BankAccount;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankTransactionRepository;
use App\Repository\BankTransactionSplitRepository;
use App\Repository\CourseReceiptPaymentRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;

final class BankTransactionManager
{
    public const TYPE_INTERNAL_TRANSFER = 'internal_transfer';

    public const STATUSES = [
        BankTransaction::STATUS_PLANNED => 'Prévue',
        BankTransaction::STATUS_REAL => 'Réelle',
    ];

    public const TYPES = [
        BankTransaction::TYPE_EXPENSE => 'Dépense',
        BankTransaction::TYPE_INCOME => 'Entrée',
        self::TYPE_INTERNAL_TRANSFER => 'Virement',
    ];

    public const SOURCES = [
        BankTransaction::SOURCE_MANUAL => 'Saisie manuelle',
        BankTransaction::SOURCE_IMPORT => 'Import',
        BankTransaction::SOURCE_RECURRING => 'Récurrence',
        BankTransaction::SOURCE_TRANSFER => 'Virement interne',
        BankTransaction::SOURCE_KIDCARE => 'Nounou',
        BankTransaction::SOURCE_LOAN => 'Échéance de prêt',
        BankTransaction::SOURCE_COURSES => 'Courses',
        BankTransaction::SOURCE_SYNC => 'Synchronisation bancaire',
        BankTransaction::SOURCE_ANTICIPATED => 'Charge anticipée',
    ];

    public function __construct(
        private readonly BankEncryptionService $encryption,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankTransactionSplitRepository $splitRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankAuditLogger $auditLogger,
        private readonly BankCategoryRuleMatcher $ruleMatcher,
        private readonly BankAlertService $alerts,
        private readonly BankAnticipatedChargeManager $anticipated,
        private readonly BankIncomeOccurrenceMatcher $occurrences,
        private readonly CourseReceiptPaymentRepository $receiptPayments,
    ) {
    }

    /**
     * Cree ou modifie une operation a partir des donnees du formulaire.
     *
     * L'origine (source) est fixee a la creation et n'est jamais modifiee ensuite: une occurrence de recurrence, une
     * echeance de pret ou un report KidCare reste reconnaissable apres edition.
     */
    public function save(User $user, BankTransaction $transaction, array $data): BankTransaction
    {
        $isNew = $transaction->getId() === null;
        if (!$isNew && $transaction->isArchived()) {
            throw new \InvalidArgumentException('Une opération archivée ne peut plus être modifiée.');
        }

        $account = $data['account'] ?? null;
        if ($account === null || $account->isLoan()) {
            throw new \InvalidArgumentException('Une opération ne peut pas être portée par un compte de prêt : choisissez le compte débité.');
        }

        $type = (string) ($data['type'] ?? BankTransaction::TYPE_EXPENSE);
        $date = $data['date'] instanceof \DateTimeInterface ? $data['date'] : new \DateTime('today');
        $status = (string) ($data['status'] ?? BankTransaction::STATUS_REAL);
        if ($status !== BankTransaction::STATUS_PLANNED && \DateTimeImmutable::createFromInterface($date)->setTime(0, 0) > new \DateTimeImmutable('today')) {
            throw new \InvalidArgumentException('Une opération datée dans le futur ne peut pas être « réelle » : choisissez le statut « prévue ».');
        }

        $before = $isNew ? null : $this->snapshot($transaction);
        $lockedBefore = !$isNew && $transaction->isVerified() ? $this->lockedState($transaction) : null;
        if (!$isNew) {
            $refusal = $this->receiptPayments->loweringRefusal($user, $transaction, abs((float) ($data['amount'] ?? 0)));
            if ($refusal !== null && !$transaction->isVerified()) {
                throw new \InvalidArgumentException($refusal);
            }
        }
        if (!$isNew && abs(abs((float) ($data['amount'] ?? 0)) - $transaction->getAbsoluteAmount()) > 0.005 && $this->splitRepository->findForTransaction($transaction) !== []) {
            throw new \InvalidArgumentException('Cette opération est ventilée : modifiez ou supprimez sa ventilation avant de changer son montant.');
        }
        if (!$isNew) {
            $this->assertReversible($user, $transaction, $type, (string) ($data['nature'] ?? ''), $data['category'] ?? null);
        }

        $transaction
            ->setUser($user)
            ->setAccount($account)
            ->setCategory($data['category'] ?? null)
            ->setDate($date)
            ->setEncryptedLabel($this->encryption->encrypt((string) ($data['label'] ?? '')) ?? '')
            ->setSignedAmount((float) ($data['amount'] ?? 0), $type)
            ->setStatus($status);
        if ($isNew) {
            $transaction->setSource((string) ($data['source'] ?? BankTransaction::SOURCE_MANUAL));
        }

        $this->ruleMatcher->apply($user, $transaction);
        // Verrou: une operation verifiee garde ce que la banque affiche (compte, date, montant, statut).
        if ($lockedBefore !== null && $lockedBefore !== $this->lockedState($transaction)) {
            throw new \InvalidArgumentException('Cette opération est vérifiée : retirez d\'abord la vérification pour changer son compte, sa date, son montant ou son statut.');
        }
        $this->applyDetails($transaction, $data, $isNew);
        if ($transaction->getStatus() === BankTransaction::STATUS_PLANNED) {
            $transaction->markUnverified();
        }
        if ($before !== null && ($transaction->isGenerated() || in_array($transaction->getSource(), [BankTransaction::SOURCE_ANTICIPATED, BankTransaction::SOURCE_COURSES], true)) && $before !== $this->snapshot($transaction)) {
            $transaction->markManuallyEdited();
        }

        $this->entityManager->persist($transaction);
        $this->auditLogger->record($user, $isNew ? 'bank.transaction.create' : 'bank.transaction.update', 'bank_transaction', $transaction->getPublicId(), [
            'amount' => $transaction->getAmount(),
            'status' => $transaction->getStatus(),
            'source' => $transaction->getSource(),
        ]);

        return $transaction;
    }

    /**
     * Une entree saisie remplace l'occurrence d'un revenu recurrent (case de remplacement du formulaire):
     * l'occurrence prend la date, le montant et le statut saisis et garde son libelle, sa
     * categorie, sa personne et sa nature. Une entree prevue ne fait que deplacer une occurrence encore prevue.
     */
    public function replaceOccurrence(User $user, BankTransaction $occurrence, BankAccount $account, \DateTimeInterface $date, float $amount, string $status): BankTransaction
    {
        $planned = $status === BankTransaction::STATUS_PLANNED;
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Seule une entrée peut remplacer l\'occurrence d\'un revenu récurrent.');
        }
        if ($occurrence->getUser()?->getId() !== $user->getId() || !$this->occurrences->fits($occurrence, $account, $date, $planned)) {
            throw new \InvalidArgumentException('Cette occurrence ne peut plus être remplacée par votre saisie : décochez la case pour créer une opération séparée.');
        }
        if (!$planned && \DateTimeImmutable::createFromInterface($date)->setTime(0, 0) > new \DateTimeImmutable('today')) {
            throw new \InvalidArgumentException('Une opération datée dans le futur ne peut pas être « réelle » : choisissez le statut « prévue ».');
        }

        $occurrence->setDate(\DateTime::createFromInterface($date))->setSignedAmount(abs($amount))
            ->setStatus($planned ? BankTransaction::STATUS_PLANNED : BankTransaction::STATUS_REAL)->markManuallyEdited();
        $this->entityManager->persist($occurrence);
        $this->auditLogger->record($user, 'bank.transaction.replace_occurrence', 'bank_transaction', $occurrence->getPublicId(), [
            'amount' => $occurrence->getAmount(),
            'status' => $occurrence->getStatus(),
        ]);

        return $occurrence;
    }

    public function setVerification(User $user, BankTransaction $transaction, bool $verified): void
    {
        if (!$transaction->isReal()) {
            throw new \InvalidArgumentException('Seules les opérations réalisées peuvent être vérifiées.');
        }

        $verifiedAt = $verified ? new \DateTime() : null;
        $this->applyVerification($transaction, $verifiedAt);

        $mirror = $transaction->getMirrorTransaction();
        if ($mirror !== null && $mirror->isReal()) {
            $this->applyVerification($mirror, $verifiedAt);
        }

        $this->alerts->onTransactionChanged($user, $transaction);
        $this->auditLogger->record(
            $user,
            $verified ? 'bank.transaction.verify' : 'bank.transaction.unverify',
            'bank_transaction',
            $transaction->getPublicId(),
        );
    }

    /** Verrou de l'archivage et de la suppression: l'operation ou son miroir est verifie. */
    public function isLocked(BankTransaction $transaction): bool
    {
        return $transaction->isVerified() || $transaction->getMirrorTransaction()?->isVerified() === true;
    }

    /**
     * Archive une operation. Pour une occurrence de recurrence ou une echeance de pret, l'archive
     * vaut "occurrence sautee": elle garde sa date d'occurrence et ne sera pas regeneree.
     */
    public function archive(User $user, BankTransaction $transaction): void
    {
        // Archiver la reservation d'une charge anticipee revient a dire qu'elle n'aura pas lieu sur sa periode.
        $charge = $transaction->getAnticipatedCharge();
        if ($charge !== null && $transaction->isAnticipatedReservation()) {
            $this->anticipated->skip($user, $charge, (string) $transaction->getAnticipatedPeriod());

            return;
        }
        if ($this->isLocked($transaction)) {
            throw new \InvalidArgumentException('Cette opération est vérifiée : retirez d\'abord la vérification pour l\'archiver.');
        }
        $transaction->archive();
        if ($transaction->getMirrorTransaction() !== null && !$transaction->getMirrorTransaction()->isArchived()) {
            $transaction->getMirrorTransaction()->archive();
        }

        $this->alerts->onTransactionChanged($user, $transaction);
        $this->auditLogger->record($user, 'bank.transaction.archive', 'bank_transaction', $transaction->getPublicId());
        if ($charge !== null) {
            // Depense rattachee archivee: sa periode n'a plus de depense, la reservation revient si elle n'est pas
            // terminee.
            $this->anticipated->synchronize($user);
        }
    }

    /**
     * Retire une operation prevue devenue sans objet (regle modifiee ou desactivee, pret solde ou cloture). Une
     * prevision non modifiee manuellement n'a aucune valeur d'historique: elle est supprimee. Une prevision modifiee
     * manuellement, ou qui porte une ventilation ou une piece jointe, est archivee.
     *
     * La jambe miroir d'un virement interne prevu suit le meme sort que l'operation. Sans cela, l'entree reste seule
     * sur le compte cible: elle fausse sa prevision et pointe vers une operation disparue.
     */
    public function discardPlanned(BankTransaction $transaction): void
    {
        if ($transaction->getStatus() !== BankTransaction::STATUS_PLANNED) {
            return;
        }
        $mirror = $this->plannedMirror($transaction);
        if ($transaction->getId() === null) {
            $this->entityManager->detach($transaction);
            if ($mirror !== null && $mirror->getId() === null) {
                $this->entityManager->detach($mirror);
            }

            return;
        }
        $keep = $transaction->isManuallyEdited() || $this->transactionRepository->hasDependents($transaction)
            || ($mirror !== null && ($mirror->isManuallyEdited() || $this->transactionRepository->hasDependents($mirror)));
        if ($keep) {
            $transaction->archive();
            if ($mirror !== null && !$mirror->isArchived()) {
                $mirror->archive();
            }

            return;
        }

        if ($mirror !== null) {
            $this->entityManager->remove($mirror);
        }
        $this->entityManager->remove($transaction);
    }

    /** Jambe miroir encore prevue d'un virement interne, ou null (pas de miroir, miroir deja realise ou disparu). */
    private function plannedMirror(BankTransaction $transaction): ?BankTransaction
    {
        try {
            $mirror = $transaction->getMirrorTransaction();

            return $mirror !== null && $mirror->getStatus() === BankTransaction::STATUS_PLANNED ? $mirror : null;
        } catch (EntityNotFoundException) {
            // Le miroir a deja disparu de la base.
            return null;
        }
    }

    /**
     * Retire les operations prevues d'une recurrence. Avec $keepEdited, celles modifiees manuellement sont conservees.
     */
    public function discardPlannedForRule(User $user, BankRecurringRule $rule, bool $keepEdited = false): int
    {
        $count = 0;
        foreach ($this->transactionRepository->findPlannedForRule($rule) as $transaction) {
            if ($keepEdited && $transaction->isManuallyEdited()) {
                continue;
            }
            $this->discardPlanned($transaction);
            ++$count;
        }
        if ($count > 0) {
            $this->auditLogger->record($user, 'bank.recurring.discard_planned', 'bank_recurring_rule', $rule->getPublicId(), ['count' => $count]);
        }

        return $count;
    }

    /** Filet de securite: retire les operations prevues encore rattachees a une recurrence inactive. */
    public function discardOrphanedPlanned(User $user): int
    {
        $count = 0;
        foreach ($this->transactionRepository->findPlannedForInactiveRules($user) as $transaction) {
            $this->discardPlanned($transaction);
            ++$count;
        }

        return $count;
    }

    /** Passe en "reelle" les operations prevues dont la date est atteinte. Elles restent a verifier. */
    public function realizeDuePlanned(User $user): int
    {
        $count = 0;
        $today = new \DateTimeImmutable('today');
        foreach ($this->transactionRepository->findDuePlanned($user, $today) as $transaction) {
            // La reservation d'une charge anticipee ne passe jamais en reelle: elle attend la depense.
            if ($transaction->getStatus() !== BankTransaction::STATUS_PLANNED || $transaction->isAnticipatedReservation()) {
                continue;
            }
            $rule = $transaction->getRecurringRule();
            if ($rule !== null && !$rule->isActive()) {
                $this->discardPlanned($transaction);
                continue;
            }
            $loan = $transaction->getLoanAccount();
            if ($loan !== null && $loan->isArchived()) {
                $this->discardPlanned($transaction);
                continue;
            }

            $transaction->setStatus(BankTransaction::STATUS_REAL);
            $mirror = $transaction->getMirrorTransaction();
            if ($mirror !== null && $mirror->getStatus() === BankTransaction::STATUS_PLANNED) {
                $mirror->setStatus(BankTransaction::STATUS_REAL);
            }
            $this->auditLogger->record($user, 'bank.transaction.realize_due', 'bank_transaction', $transaction->getPublicId());
            ++$count;
        }

        return $count;
    }

    public function label(BankTransaction $transaction): string
    {
        return $this->encryption->decrypt($transaction->getEncryptedLabel());
    }

    public function sourceLabel(BankTransaction $transaction): string
    {
        return self::SOURCES[$transaction->getSource()] ?? $transaction->getSource();
    }

    public function statusLabel(BankTransaction $transaction): string
    {
        return self::STATUSES[$transaction->getStatus()] ?? $transaction->getStatus();
    }

    private function applyVerification(BankTransaction $transaction, ?\DateTimeInterface $verifiedAt): void
    {
        if ($verifiedAt !== null) {
            $transaction->markVerified($verifiedAt);

            return;
        }

        $transaction->markUnverified();
    }

    /** @return array<string, mixed> valeurs dont le changement vaut modification manuelle */
    private function snapshot(BankTransaction $transaction): array
    {
        return [
            'account' => $transaction->getAccount()?->getPublicId(),
            'category' => $transaction->getCategory()?->getPublicId(),
            'date' => $transaction->getDate()->format('Y-m-d'),
            'label' => $this->label($transaction),
            'amount' => number_format($transaction->getAmount(), 2, '.', ''),
            'status' => $transaction->getStatus(),
        ];
    }

    /**
     * Verifie plusieurs operations d'un coup. Les operations prevues ou deja verifiees sont ignorees.
     *
     * @param iterable<BankTransaction> $transactions
     *
     * @return int nombre d'operations effectivement verifiees
     */
    public function verifyMany(User $user, iterable $transactions): int
    {
        $count = 0;
        $now = new \DateTime();
        foreach ($transactions as $transaction) {
            if (!$transaction->isReal() || $transaction->isVerified()) {
                continue;
            }
            $this->applyVerification($transaction, $now);
            $mirror = $transaction->getMirrorTransaction();
            if ($mirror !== null && $mirror->isReal() && !$mirror->isVerified()) {
                $this->applyVerification($mirror, $now);
            }
            $this->alerts->onTransactionChanged($user, $transaction);
            ++$count;
        }
        if ($count > 0) {
            $this->auditLogger->record($user, 'bank.transaction.verify_many', 'bank_transaction', null, ['count' => $count]);
        }

        return $count;
    }

    /**
     * Range plusieurs operations dans une categorie (null: sans categorie). Les virements internes et les
     * operations ventilees sont ignores.
     *
     * @param iterable<BankTransaction> $transactions
     */
    public function categorizeMany(User $user, iterable $transactions, ?BankCategory $category): int
    {
        $count = 0;
        foreach ($transactions as $transaction) {
            if ($transaction->isTransfer() || $this->splitRepository->hasSplits($transaction)) {
                continue;
            }
            $transaction->setCategory($category);
            if ($transaction->getType() === BankTransaction::TYPE_INCOME) {
                $transaction->setNature($category?->resolveIncomeNature() ?? BankTransaction::NATURE_INCOME);
            }
            ++$count;
        }
        if ($count > 0) {
            $this->auditLogger->record($user, 'bank.transaction.categorize_many', 'bank_transaction', null, ['count' => $count, 'category' => $category?->getPublicId()]);
        }

        return $count;
    }

    /**
     * Attribue plusieurs operations a une personne du foyer (null: le foyer).
     *
     * @param iterable<BankTransaction> $transactions
     */
    public function assignMany(User $user, iterable $transactions, ?BankHouseholdMember $member): int
    {
        $count = 0;
        foreach ($transactions as $transaction) {
            $transaction->setMember($member);
            ++$count;
        }
        if ($count > 0) {
            $this->auditLogger->record($user, 'bank.transaction.assign_many', 'bank_transaction', null, ['count' => $count, 'member' => $member?->getPublicId()]);
        }

        return $count;
    }

    /**
     * Nature, caractere exceptionnel et personne concernee.
     *
     * - nature: seulement pour une entree; a defaut de choix, celle que donne la categorie;
     * - personne: la cle "member" fait foi quand elle est fournie; sinon une nouvelle operation prend
     *   la personne par defaut de son compte et une operation existante garde la sienne.
     *
     * @param array<string, mixed> $data
     */
    private function applyDetails(BankTransaction $transaction, array $data, bool $isNew): void
    {
        if ($transaction->getType() === BankTransaction::TYPE_INCOME) {
            $nature = (string) ($data['nature'] ?? '');
            $transaction->setNature(isset(BankTransaction::NATURES[$nature]) ? $nature : ($transaction->getCategory()?->resolveIncomeNature() ?? BankTransaction::NATURE_INCOME));
        } else {
            $transaction->setNature(null);
        }
        if (array_key_exists('isExceptional', $data)) {
            $transaction->setIsExceptional((bool) $data['isExceptional']);
        }
        if (array_key_exists('member', $data)) {
            $transaction->setMember($data['member']);
        } elseif ($isNew) {
            $transaction->setMember($transaction->getAccount()?->getDefaultMember());
        }
    }

    /**
     * Une operation ventilee, ou qui paie un ticket de courses, garde son sens: sa ventilation et le ticket sont ecrits
     * pour lui. Une entree ventilee ne prend pas non plus une nature que les categories de sa ventilation excluent.
     *
     * @throws \InvalidArgumentException avec le motif, et les tickets a detacher le cas echeant
     */
    private function assertReversible(User $user, BankTransaction $transaction, string $type, string $nature, ?BankCategory $category): void
    {
        $income = $type === BankTransaction::TYPE_INCOME;
        $turned = $income !== ($transaction->getAmount() >= 0);
        if ($turned) {
            $refusal = $this->receiptPayments->refusal($user, $transaction, $income ? 'ne peut pas devenir une entrée' : 'ne peut pas devenir une dépense');
            if ($refusal !== null) {
                throw new \InvalidArgumentException($refusal);
            }
        }
        $nature = isset(BankTransaction::NATURES[$nature]) ? $nature : ($category?->resolveIncomeNature() ?? BankTransaction::NATURE_INCOME);
        if (!$turned && (!$income || $nature === $transaction->getNature())) {
            return;
        }
        $splits = $this->splitRepository->findForTransaction($transaction);
        if ($turned && $splits !== []) {
            throw new \InvalidArgumentException('Cette opération est ventilée : supprimez sa ventilation avant de changer son type (dépense ou entrée).');
        }
        foreach ($splits as $split) {
            $refusal = BankChoiceProvider::categoryRefusal($split->getCategory(), $type, $nature);
            if ($refusal !== null) {
                throw new \InvalidArgumentException('Cette opération est ventilée, et sa ventilation ne convient pas à cette nature : supprimez-la ou modifiez-la d\'abord. ' . $refusal);
            }
        }
    }

    /** @return array<string, mixed> ce qu'une verification fige */
    private function lockedState(BankTransaction $transaction): array
    {
        return [
            'account' => $transaction->getAccount()?->getPublicId(),
            'date' => $transaction->getDate()->format('Y-m-d'),
            'amount' => number_format($transaction->getAmount(), 2, '.', ''),
            'status' => $transaction->getStatus(),
        ];
    }
}
