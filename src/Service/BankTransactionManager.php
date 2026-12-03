<?php

namespace App\Service;

use App\Entity\BankCategory;
use App\Entity\BankHouseholdMember;
use App\Entity\BankRecurringRule;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankTransactionRepository;
use App\Repository\BankTransactionSplitRepository;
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
        BankTransaction::SOURCE_KIDCARE => 'KidCare',
        BankTransaction::SOURCE_LOAN => 'Échéance de prêt',
        BankTransaction::SOURCE_COURSES => 'Courses',
        BankTransaction::SOURCE_SYNC => 'Synchronisation bancaire',
    ];

    public function __construct(
        private readonly BankEncryptionService $encryption,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankTransactionSplitRepository $splitRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankAuditLogger $auditLogger,
        private readonly BankCategoryRuleMatcher $ruleMatcher,
        private readonly BankAlertService $alerts,
    ) {
    }

    /**
     * Cree ou modifie une operation a partir des donnees du formulaire.
     *
     * L'origine (source) est fixee a la creation et n'est plus jamais modifiee: une occurrence de
     * recurrence, une echeance de pret ou un report KidCare reste reconnaissable apres edition.
     */
    public function save(User $user, BankTransaction $transaction, array $data): BankTransaction
    {
        $isNew = $transaction->getId() === null;
        if (!$isNew && $transaction->isArchived()) {
            throw new \InvalidArgumentException('Une opération archivée ne peut plus être modifiée.');
        }

        $account = $data['account'] ?? null;
        if ($account === null || $account->isLoan()) {
            throw new \InvalidArgumentException('Une opération ne peut pas être portée par un compte de prêt : choisis le compte débité.');
        }

        $type = (string) ($data['type'] ?? BankTransaction::TYPE_EXPENSE);
        $date = $data['date'] instanceof \DateTimeInterface ? $data['date'] : new \DateTime('today');
        $status = (string) ($data['status'] ?? BankTransaction::STATUS_REAL);
        if ($status !== BankTransaction::STATUS_PLANNED && \DateTimeImmutable::createFromInterface($date)->setTime(0, 0) > new \DateTimeImmutable('today')) {
            throw new \InvalidArgumentException('Une opération datée dans le futur ne peut pas être « réelle » : choisis le statut « prévue ».');
        }

        $before = $isNew ? null : $this->snapshot($transaction);
        $lockedBefore = !$isNew && $transaction->isVerified() ? $this->lockedState($transaction) : null;
        if (!$isNew && abs(abs((float) ($data['amount'] ?? 0)) - $transaction->getAbsoluteAmount()) > 0.005 && $this->splitRepository->findForTransaction($transaction) !== []) {
            throw new \InvalidArgumentException('Cette opération est ventilée : modifie ou supprime sa ventilation avant de changer son montant.');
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
            throw new \InvalidArgumentException('Cette opération est vérifiée : retire d\'abord la vérification pour changer son compte, sa date, son montant ou son statut.');
        }
        $this->applyDetails($transaction, $data, $isNew);
        if ($transaction->getStatus() === BankTransaction::STATUS_PLANNED) {
            $transaction->markUnverified();
        }
        if ($before !== null && $transaction->isGenerated() && $before !== $this->snapshot($transaction)) {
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

    /**
     * Archive une operation. Pour une occurrence de recurrence ou une echeance de pret, l'archive
     * vaut "occurrence sautee": elle garde sa date d'occurrence et ne sera pas regeneree.
     */
    public function archive(User $user, BankTransaction $transaction): void
    {
        if ($transaction->isVerified() || $transaction->getMirrorTransaction()?->isVerified()) {
            throw new \InvalidArgumentException('Cette opération est vérifiée : retire d\'abord la vérification pour l\'archiver.');
        }
        $transaction->archive();
        if ($transaction->getMirrorTransaction() !== null && !$transaction->getMirrorTransaction()->isArchived()) {
            $transaction->getMirrorTransaction()->archive();
        }

        $this->alerts->onTransactionChanged($user, $transaction);
        $this->auditLogger->record($user, 'bank.transaction.archive', 'bank_transaction', $transaction->getPublicId());
    }

    /**
     * Retire une operation prevue devenue sans objet (regle modifiee ou desactivee, pret solde ou cloture).
     * Une prevision jamais retouchee n'a aucune valeur d'historique: elle est supprimee. Une prevision
     * retouchee a la main, ou qui porte une ventilation ou une piece jointe, est archivee.
     *
     * La jambe miroir d'un virement interne prevu suit le meme sort que l'operation. Sans cela, l'entree
     * restait seule sur le compte cible: elle faussait sa prevision et pointait vers une operation disparue.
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
            // Le miroir a deja disparu de la base (donnees anterieures au correctif).
            return null;
        }
    }

    /** Retire les operations prevues d'une recurrence. Avec $keepEdited, celles retouchees a la main sont conservees. */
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
            if ($transaction->getStatus() !== BankTransaction::STATUS_PLANNED) {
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

    /** @return array<string, mixed> valeurs dont le changement vaut "retouche a la main" */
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
