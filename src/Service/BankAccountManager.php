<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\User;
use App\Form\BankAccountType;
use App\Repository\BankTransactionRepository;
use Doctrine\ORM\EntityManagerInterface;

final class BankAccountManager
{
    public const TYPES = [
        BankAccount::TYPE_CURRENT => 'Compte courant',
        BankAccount::TYPE_SAVINGS => 'Livret / épargne',
        BankAccount::TYPE_LOAN => 'Prêt',
    ];

    public function __construct(
        private readonly BankEncryptionService $encryption,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankAuditLogger $auditLogger,
        private readonly BankLoanStatementBook $statementBook,
    ) {
    }

    /**
     * Cree ou modifie un compte. Pour un pret, l'echeancier doit ensuite etre resynchronise
     * (BankLoanScheduleGenerator::synchronizeLoan) une fois le compte enregistre.
     */
    public function save(User $user, BankAccount $account, array $data): BankAccount
    {
        $isNew = $account->getId() === null;
        $type = (string) ($data['type'] ?? BankAccount::TYPE_CURRENT);
        if (!isset(self::TYPES[$type])) {
            throw new \InvalidArgumentException('Type de compte inconnu.');
        }

        $account
            ->setUser($user)
            ->setEncryptedName($this->encryption->encrypt(trim((string) ($data['name'] ?? ''))) ?? '')
            ->setType($type)
            ->setOwnerMember($data['ownerMember'] ?? null);

        if ($account->isLoan()) {
            $this->applyLoanData($account, $data, $isNew);
        } else {
            $account
                ->setEncryptedIban($this->encryption->encrypt($this->nullableString($data['iban'] ?? null)))
                ->setInitialBalance((float) ($data['initialBalance'] ?? 0))
                ->setInitialBalanceDate($data['initialBalanceDate'] instanceof \DateTimeInterface ? $data['initialBalanceDate'] : new \DateTime('today'))
                ->setDefaultMember($data['defaultMember'] ?? null)
                ->setLowBalanceThreshold(isset($data['lowBalanceThreshold']) && $data['lowBalanceThreshold'] !== '' ? (float) $data['lowBalanceThreshold'] : null)
                ->setLoanInsuranceMonthly(null)
                ->setLoanInitialCapital(null)
                ->setLoanReferenceCapital(null)
                ->setLoanReferenceDate(null)
                ->setLoanAnnualRate(null)
                ->setLoanEndDate(null)
                ->setLoanMonthlyPayment(null)
                ->setLoanPaymentDay(null)
                ->setLoanDebitAccount(null)
                ->setLoanCategory(null);
        }

        // La categorie des echeances s'applique a toutes les echeances existantes du pret
        // (prevues et realisees), pour des statistiques coherentes.
        if (!$isNew && $account->isLoan()) {
            foreach ($this->transactionRepository->findAllForLoan($account) as $installment) {
                if ($installment->getCategory() !== $account->getLoanCategory()) {
                    $installment->setCategory($account->getLoanCategory());
                }
            }
        }

        $this->entityManager->persist($account);
        // Le constat de capital d'un pret entre dans son historique (courbe reelle, estimation du taux).
        $this->statementBook->recordReference($user, $account);
        $this->auditLogger->record($user, $isNew ? 'bank.account.create' : 'bank.account.update', 'bank_account', $account->getPublicId(), [
            'type' => $account->getType(),
        ]);

        return $account;
    }

    /** Archive un compte qui n'est pas un pret. Les prets passent par BankLoanManager::close(). */
    public function archive(User $user, BankAccount $account): void
    {
        $account->archive();
        $this->auditLogger->record($user, 'bank.account.archive', 'bank_account', $account->getPublicId());
    }

    public function typeLabel(BankAccount $account): string
    {
        return self::TYPES[$account->getType()] ?? $account->getType();
    }

    /**
     * Solde du jour d'un compte: solde initial plus operations realisees jusqu'a aujourd'hui.
     * Un pret ne porte aucune operation: son etat se lit dans BankLoanCalculator.
     */
    public function balance(BankAccount $account): float
    {
        if ($account->isLoan()) {
            return 0.0;
        }

        return round($account->getInitialBalance() + $this->transactionRepository->sumRealForAccount($account), 2);
    }

    public function projectedBalance(BankAccount $account, ?\DateTimeInterface $referenceDate): ?float
    {
        if ($referenceDate === null) {
            return null;
        }

        return round($this->balance($account) + $this->plannedNetUntil($account, $referenceDate), 2);
    }

    /**
     * Ce qui est encore prevu sur le compte de demain a la date donnee, sorties et entrees separees.
     *
     * @return array{out: float, in: float} montants positifs
     */
    public function plannedFlowsUntil(BankAccount $account, \DateTimeInterface $referenceDate): array
    {
        return $this->transactionRepository->sumPlannedFlowsForAccountUntil($account, new \DateTimeImmutable('tomorrow'), $referenceDate);
    }

    public function plannedNetUntil(BankAccount $account, \DateTimeInterface $referenceDate): float
    {
        return round($this->transactionRepository->sumPlannedForAccountUntil(
            $account,
            new \DateTimeImmutable('tomorrow'),
            $referenceDate,
        ), 2);
    }

    public function countsForSpendableBalance(BankAccount $account): bool
    {
        return $account->getType() === BankAccount::TYPE_CURRENT;
    }

    public function displayName(BankAccount $account): string
    {
        return $this->encryption->decrypt($account->getEncryptedName());
    }

    public function displayIban(BankAccount $account): string
    {
        return $this->encryption->decrypt($account->getEncryptedIban());
    }

    /** @param array<string, mixed> $data */
    private function applyLoanData(BankAccount $account, array $data, bool $isNew): void
    {
        $previousCapital = $account->getLoanReferenceCapital();
        $previousDate = $account->getLoanReferenceDate();
        $previousInitial = $account->getLoanInitialCapital();
        $previousFunds = $account->getLoanFundsDate();

        $initialCapital = $data['loanInitialCapital'] ?? null;
        $referenceCapital = $data['loanReferenceCapital'] ?? null;
        if (($referenceCapital === null || $referenceCapital === '') && $isNew) {
            // Pret tout juste contracte: le capital restant est le montant emprunte.
            $referenceCapital = $initialCapital;
        }
        $referenceDate = ($data['loanReferenceDate'] ?? null) instanceof \DateTimeInterface
            ? \DateTimeImmutable::createFromInterface($data['loanReferenceDate'])->setTime(0, 0)
            : null;

        $account
            ->setEncryptedIban(null)
            ->setInitialBalance(0)
            ->setLoanInitialCapital($initialCapital)
            ->setLoanReferenceCapital($referenceCapital)
            ->setLoanAnnualRate($data['loanAnnualRate'] ?? null)
            ->setLoanEndDate(($data['loanEndDate'] ?? null) instanceof \DateTimeInterface ? $data['loanEndDate'] : null)
            ->setLoanMonthlyPayment($data['loanMonthlyPayment'] ?? null)
            ->setLoanPaymentDay($data['loanPaymentDay'] ?? null)
            ->setLoanDebitAccount($data['loanDebitAccount'] ?? null)
            ->setLoanCategory($data['loanCategory'] ?? null)
            ->setLoanInsuranceMonthly(isset($data['loanInsuranceMonthly']) && $data['loanInsuranceMonthly'] !== '' ? (float) $data['loanInsuranceMonthly'] : null)
            ->setDefaultMember(null)
            ->setLowBalanceThreshold(null);

        $start = (string) ($data['loanStart'] ?? BankAccountType::START_STARTED);
        $today = new \DateTimeImmutable('today');
        $date = static fn (mixed $value): ?\DateTimeImmutable => $value instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($value)->setTime(0, 0) : null;
        $initialChanged = $previousInitial === null || $initialCapital === null || abs($previousInitial - (float) $initialCapital) > 0.005;
        if ($start === BankAccountType::START_LATER) {
            // Pret qui commence plus tard, sans differe: rien n'est rembourse avant la premiere echeance, le
            // capital restant du est le montant emprunte, constate le jour de la saisie.
            $first = $date($data['loanFirstPaymentDate'] ?? null);
            $account->clearLoanStart()->setLoanFirstPaymentDate($first);
            if ($first !== null) {
                $account->setLoanPaymentDay((int) $first->format('j'));
            }
            if ($isNew || $initialChanged || $previousDate === null || $previousDate > $today) {
                $account->setLoanReferenceCapital($initialCapital)->setLoanReferenceDate($today);
            }

            return;
        }
        if ($start === BankAccountType::START_DEFERRAL) {
            // Differe: le capital restant du est le montant emprunte au versement des fonds; il evolue ensuite
            // selon le differe (interets et assurance ajoutes au capital, ou non). Un constat de capital fait
            // pendant le differe (recalage) est garde tant que les fonds et le montant ne changent pas.
            $funds = $date($data['loanFundsDate'] ?? null);
            $interestPaid = !empty($data['loanDeferralInterestPaid']);
            $insurancePaid = !empty($data['loanDeferralInsurancePaid']);
            $account->clearLoanStart()
                ->setLoanFundsDate($funds)
                ->setLoanDeferralMonths(isset($data['loanDeferralMonths']) ? (int) $data['loanDeferralMonths'] : null)
                ->setLoanDeferralInterestPaid($interestPaid)
                ->setLoanDeferralInsurancePaid($insurancePaid)
                ->setLoanDeferralInsuranceToCapital(!$insurancePaid && ($data['loanDeferralInsuranceToCapital'] ?? null) === 'capital')
                ->setLoanDeferralPayment($interestPaid || $insurancePaid ? ($data['loanDeferralPayment'] ?? null) : null);
            $fundsChanged = $funds === null || $previousFunds === null || $funds->format('Y-m-d') !== $previousFunds->format('Y-m-d');
            if ($isNew || $initialChanged || $fundsChanged || $previousDate === null || $previousDate < $funds) {
                $account->setLoanReferenceCapital($initialCapital)->setLoanReferenceDate($funds);
            }

            return;
        }
        // Pret deja en cours de remboursement: un depart encore a venir n'a plus lieu d'etre. Un differe deja
        // termine reste enregistre: il explique le capital tant que le constat date d'avant sa fin.
        $first = BankLoanCalculator::firstCapitalDate($account);
        if ($first !== null && $first > $today) {
            $account->clearLoanStart();
        }

        $capitalChanged = $previousCapital === null
            || $account->getLoanReferenceCapital() === null
            || abs($previousCapital - $account->getLoanReferenceCapital()) > 0.005;
        $dateChanged = $referenceDate !== null && ($previousDate === null || $referenceDate->format('Y-m-d') !== $previousDate->format('Y-m-d'));

        if ($account->getLoanReferenceCapital() === null) {
            $account->setLoanReferenceDate(null);
        } elseif ($dateChanged) {
            $account->setLoanReferenceDate($referenceDate);
        } elseif ($capitalChanged || $previousDate === null) {
            // Un nouveau montant sans nouvelle date est un constat fait aujourd'hui.
            $account->setLoanReferenceDate(new \DateTimeImmutable('today'));
        }
    }

    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }
}
