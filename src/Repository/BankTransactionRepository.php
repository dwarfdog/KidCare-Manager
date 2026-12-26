<?php

namespace App\Repository;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankRecurringRule;
use App\Entity\BankTransaction;
use App\Entity\MonthlyPayment;
use App\Entity\BankImportBatch;
use App\Entity\User;
use App\Model\BankTransactionListCriteria;
use App\Model\BankTransactionPage;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<BankTransaction> */
class BankTransactionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BankTransaction::class);
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?BankTransaction
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.user = :user')
            ->andWhere('t.publicId = :publicId')
            ->setParameter('user', $user)
            ->setParameter('publicId', $publicId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @return BankTransaction[] */
    public function findRecentForUser(User $user, int $limit = 20): array
    {
        // Operations recentes deja passees, sur comptes actifs: le futur (prevu) et les comptes archives sont exclus.
        return $this->createQueryBuilder('t')
            ->join('t.account', 'a')
            ->andWhere('t.user = :user')
            ->andWhere('t.archivedAt IS NULL')
            ->andWhere('a.archivedAt IS NULL')
            ->andWhere('t.date <= :today')
            ->andWhere('t.status IN (:realStatuses)')
            ->setParameter('user', $user)
            ->setParameter('today', (new \DateTimeImmutable('today'))->format('Y-m-d'))
            ->setParameter('realStatuses', $this->realStatuses())
            ->orderBy('t.date', 'DESC')
            ->addOrderBy('t.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /** @return BankTransaction[] */
    public function findRealForAccount(BankAccount $account, int $limit = 200): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.account = :account')
            ->andWhere('t.archivedAt IS NULL')
            ->andWhere('t.status IN (:realStatuses)')
            ->setParameter('account', $account)
            ->setParameter('realStatuses', $this->realStatuses())
            ->orderBy('t.date', 'DESC')
            ->addOrderBy('t.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function findRealPageForAccount(BankAccount $account, BankTransactionListCriteria $criteria): BankTransactionPage
    {
        $query = $this->accountListQuery($account, $criteria, false)->getQuery();
        $paginator = new Paginator($query, true);
        $total = count($paginator);
        $pages = max(1, (int) ceil($total / $criteria->perPage));
        $page = min($criteria->page, $pages);

        $query
            ->setFirstResult(($page - 1) * $criteria->perPage)
            ->setMaxResults($criteria->perPage);

        /** @var BankTransaction[] $items */
        $items = iterator_to_array($paginator->getIterator(), false);

        return new BankTransactionPage($items, $total, $page, $pages, $criteria->perPage);
    }

    /** Page de la liste "Operations": tous les comptes actifs de l'utilisateur, filtres appliques. */
    public function findPageForUser(User $user, BankTransactionListCriteria $criteria): BankTransactionPage
    {
        $query = $this->userListQuery($user, $criteria)->getQuery();
        $paginator = new Paginator($query, true);
        $total = count($paginator);
        $pages = max(1, (int) ceil($total / $criteria->perPage));
        $page = min($criteria->page, $pages);
        $query
            ->setFirstResult(($page - 1) * $criteria->perPage)
            ->setMaxResults($criteria->perPage);

        /** @var BankTransaction[] $items */
        $items = iterator_to_array($paginator->getIterator(), false);

        return new BankTransactionPage($items, $total, $page, $pages, $criteria->perPage);
    }

    /**
     * Totaux de la liste "Operations" pour les filtres donnes, virements internes exclus.
     *
     * @return array{income: float, expense: float, net: float}
     */
    public function totalsForUser(User $user, BankTransactionListCriteria $criteria): array
    {
        $row = $this->userListQuery($user, $criteria)
            ->resetDQLPart('orderBy')
            ->select('COALESCE(SUM(CASE WHEN t.amount > 0 THEN t.amount ELSE 0 END), 0) AS income')
            ->addSelect('COALESCE(SUM(CASE WHEN t.amount < 0 THEN -t.amount ELSE 0 END), 0) AS expense')
            ->andWhere('t.type NOT IN (:transferTypes)')
            ->setParameter('transferTypes', [BankTransaction::TYPE_TRANSFER_IN, BankTransaction::TYPE_TRANSFER_OUT])
            ->getQuery()
            ->getSingleResult();
        $income = round((float) $row['income'], 2);
        $expense = round((float) $row['expense'], 2);

        return ['income' => $income, 'expense' => $expense, 'net' => round($income - $expense, 2)];
    }

    public function findRealPageNumberForTransaction(BankAccount $account, BankTransaction $transaction, BankTransactionListCriteria $criteria): ?int
    {
        $rows = $this->accountListQuery($account, $criteria->withPage(1), false)
            ->select('t.publicId AS publicId')
            ->getQuery()
            ->getArrayResult();

        foreach ($rows as $position => $row) {
            if (($row['publicId'] ?? null) === $transaction->getPublicId()) {
                return intdiv($position, $criteria->perPage) + 1;
            }
        }

        return null;
    }

    /** @return BankTransaction[] */
    public function findPlannedForAccountUntilFiltered(BankAccount $account, \DateTimeInterface $to, BankTransactionListCriteria $criteria): array
    {
        $from = new \DateTimeImmutable('tomorrow');
        if ($criteria->from !== null && $criteria->from > $from) {
            $from = $criteria->from;
        }

        $periodEnd = \DateTimeImmutable::createFromInterface($to);
        if ($criteria->to !== null && $criteria->to < $periodEnd) {
            $periodEnd = $criteria->to;
        }
        if ($from > $periodEnd) {
            return [];
        }

        return $this->accountListQuery($account, $criteria, true)
            ->andWhere('t.date >= :plannedFrom')
            ->andWhere('t.date <= :plannedTo')
            ->setParameter('plannedFrom', $from->format('Y-m-d'))
            ->setParameter('plannedTo', $periodEnd->format('Y-m-d'))
            ->getQuery()
            ->getResult();
    }

    /** @return BankTransaction[] */
    public function findArchivedForUser(User $user, int $limit = 200): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.user = :user')
            ->andWhere('t.archivedAt IS NOT NULL')
            // Une echeance reportee en fin de pret n'est pas une operation archivee: elle se retrouve sur la page du
            // pret.
            ->andWhere('NOT EXISTS (SELECT p.id FROM App\Entity\BankLoanPostponement p WHERE p.transaction = t)')
            ->setParameter('user', $user)
            ->orderBy('t.archivedAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /** @return BankTransaction[] */
    public function findForAccountPeriod(BankAccount $account, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.account = :account')
            ->andWhere('t.archivedAt IS NULL')
            ->andWhere('t.date BETWEEN :fromDate AND :toDate')
            ->setParameter('account', $account)
            ->setParameter('fromDate', $from->format('Y-m-d'))
            ->setParameter('toDate', $to->format('Y-m-d'))
            ->orderBy('t.date', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** @return BankTransaction[] */
    public function findForPeriod(User $user, \DateTimeInterface $from, \DateTimeInterface $to, bool $realOnly = false): array
    {
        $qb = $this->createQueryBuilder('t')
            ->join('t.account', 'a')
            ->andWhere('t.user = :user')
            ->andWhere('t.archivedAt IS NULL')
            ->andWhere('a.archivedAt IS NULL')
            ->andWhere('t.date BETWEEN :fromDate AND :toDate')
            ->setParameter('user', $user)
            ->setParameter('fromDate', $from->format('Y-m-d'))
            ->setParameter('toDate', $to->format('Y-m-d'))
            ->orderBy('t.date', 'ASC')
            ->addOrderBy('t.id', 'ASC');

        if ($realOnly) {
            $qb->andWhere('t.status IN (:statuses)')
                ->setParameter('statuses', $this->realStatuses());
        }

        return $qb->getQuery()->getResult();
    }

    public function sumRealForAccount(BankAccount $account): float
    {
        $sum = $this->createQueryBuilder('t')
            ->select('COALESCE(SUM(t.amount), 0)')
            ->andWhere('t.account = :account')
            ->andWhere('t.archivedAt IS NULL')
            ->andWhere('t.status IN (:statuses)')
            ->setParameter('account', $account)
            ->setParameter('statuses', $this->realStatuses())
            ->getQuery()
            ->getSingleScalarResult();

        return (float) $sum;
    }

    public function sumPlannedForAccountUntil(BankAccount $account, \DateTimeInterface $from, \DateTimeInterface $to): float
    {
        if ($from > $to) {
            return 0.0;
        }

        // Somme de periode de vie: les recurrences "reservees a la periode suivante" sont exclues.
        $sum = $this->createQueryBuilder('t')
            ->select('COALESCE(SUM(t.amount), 0)')
            ->leftJoin('t.recurringRule', 'r')
            ->andWhere('t.account = :account')
            ->andWhere('t.archivedAt IS NULL')
            ->andWhere('t.status = :status')
            ->andWhere('t.date BETWEEN :fromDate AND :toDate')
            ->andWhere('r.id IS NULL OR r.periodAttachment <> :nextAttachment')
            ->setParameter('account', $account)
            ->setParameter('status', BankTransaction::STATUS_PLANNED)
            ->setParameter('fromDate', $from->format('Y-m-d'))
            ->setParameter('toDate', $to->format('Y-m-d'))
            ->setParameter('nextAttachment', \App\Entity\BankRecurringRule::ATTACHMENT_NEXT)
            ->getQuery()
            ->getSingleScalarResult();

        return (float) $sum;
    }

    /**
     * Sorties et entrees prevues d'un compte sur une periode, separees (memes regles que sumPlannedForAccountUntil).
     *
     * @return array{out: float, in: float} montants positifs
     */
    public function sumPlannedFlowsForAccountUntil(BankAccount $account, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        if ($from > $to) {
            return ['out' => 0.0, 'in' => 0.0];
        }

        $row = $this->createQueryBuilder('t')
            ->select('COALESCE(SUM(CASE WHEN t.amount < 0 THEN -t.amount ELSE 0 END), 0) AS outflow')
            ->addSelect('COALESCE(SUM(CASE WHEN t.amount > 0 THEN t.amount ELSE 0 END), 0) AS inflow')
            ->leftJoin('t.recurringRule', 'r')
            ->andWhere('t.account = :account')
            ->andWhere('t.archivedAt IS NULL')
            ->andWhere('t.status = :status')
            ->andWhere('t.date BETWEEN :fromDate AND :toDate')
            ->andWhere('r.id IS NULL OR r.periodAttachment <> :nextAttachment')
            ->setParameter('account', $account)
            ->setParameter('status', BankTransaction::STATUS_PLANNED)
            ->setParameter('fromDate', $from->format('Y-m-d'))
            ->setParameter('toDate', $to->format('Y-m-d'))
            ->setParameter('nextAttachment', \App\Entity\BankRecurringRule::ATTACHMENT_NEXT)
            ->getQuery()
            ->getSingleResult();

        return ['out' => round((float) $row['outflow'], 2), 'in' => round((float) $row['inflow'], 2)];
    }

    /** @return BankTransaction[] */
    public function findDuePlanned(User $user, \DateTimeInterface $date): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.user = :user')
            ->andWhere('t.archivedAt IS NULL')
            ->andWhere('t.status = :status')
            ->andWhere('t.date <= :date')
            ->setParameter('user', $user)
            ->setParameter('status', BankTransaction::STATUS_PLANNED)
            ->setParameter('date', $date->format('Y-m-d'))
            ->getQuery()
            ->getResult();
    }

    public function findOneByImportHash(User $user, BankAccount $account, string $hash): ?BankTransaction
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.user = :user')
            ->andWhere('t.account = :account')
            ->andWhere('t.importHash = :hash')
            ->setParameter('user', $user)
            ->setParameter('account', $account)
            ->setParameter('hash', $hash)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @return BankTransaction[] */
    public function findForImportBatch(User $user, BankImportBatch $batch): array
    {
        return $this->createQueryBuilder('t')->andWhere('t.user = :user')->andWhere('t.importBatch = :batch')->setParameter('user', $user)->setParameter('batch', $batch)->getQuery()->getResult();
    }

    public function findOneForMonthlyPayment(User $user, MonthlyPayment $payment): ?BankTransaction
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.user = :user')
            ->andWhere('t.monthlyPayment = :payment')
            ->andWhere('t.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('payment', $payment)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @return BankTransaction[] */
    public function findAllForLoan(BankAccount $loanAccount): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.loanAccount = :loan')
            ->andWhere('t.archivedAt IS NULL')
            ->setParameter('loan', $loanAccount)
            ->getQuery()
            ->getResult();
    }

    /** @return BankTransaction[] */
    public function findPlannedForRule(\App\Entity\BankRecurringRule $rule): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.recurringRule = :rule')
            ->andWhere('t.status = :status')
            ->andWhere('t.archivedAt IS NULL')
            ->setParameter('rule', $rule)
            ->setParameter('status', BankTransaction::STATUS_PLANNED)
            ->getQuery()
            ->getResult();
    }

    /**
     * Operations planifiees rattachees a une recurrence inactive (a ne pas compter).
     *
     * @return BankTransaction[]
     */
    public function findPlannedForInactiveRules(User $user): array
    {
        return $this->createQueryBuilder('t')
            ->join('t.recurringRule', 'r')
            ->andWhere('t.user = :user')
            ->andWhere('t.status = :status')
            ->andWhere('t.archivedAt IS NULL')
            ->andWhere('r.isActive = false')
            ->setParameter('user', $user)
            ->setParameter('status', BankTransaction::STATUS_PLANNED)
            ->getQuery()
            ->getResult();
    }

    /**
     * Dates d'occurrence deja connues, par recurrence, archives comprises.
     *
     * @return array<int, list<string>> identifiant de regle => dates au format Y-m-d
     */
    public function occurrenceDatesByRule(User $user): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT recurring_rule_id AS rule_id, occurrence_date FROM bank_transaction WHERE user_id = :user AND recurring_rule_id IS NOT NULL AND occurrence_date IS NOT NULL',
            ['user' => $user->getId()],
        );
        $dates = [];
        foreach ($rows as $row) {
            $dates[(int) $row['rule_id']][] = substr((string) $row['occurrence_date'], 0, 10);
        }

        return $dates;
    }

    /** @return list<string> dates au format Y-m-d, archives comprises */
    public function occurrenceDatesForRule(\App\Entity\BankRecurringRule $rule): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT occurrence_date FROM bank_transaction WHERE recurring_rule_id = :rule AND occurrence_date IS NOT NULL',
            ['rule' => $rule->getId()],
        );

        return array_map(static fn (mixed $date): string => substr((string) $date, 0, 10), $rows);
    }

    /** @return list<string> dates au format Y-m-d, archives comprises */
    public function occurrenceDatesForLoan(BankAccount $loan): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT occurrence_date FROM bank_transaction WHERE loan_account_id = :loan AND occurrence_date IS NOT NULL',
            ['loan' => $loan->getId()],
        );

        return array_map(static fn (mixed $date): string => substr((string) $date, 0, 10), $rows);
    }

    /**
     * Dates d'occurrence deja connues, par pret, archives comprises.
     *
     * @return array<int, list<string>> identifiant du pret => dates au format Y-m-d
     */
    public function occurrenceDatesByLoan(User $user): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT loan_account_id AS loan_id, occurrence_date FROM bank_transaction WHERE user_id = :user AND loan_account_id IS NOT NULL AND occurrence_date IS NOT NULL',
            ['user' => $user->getId()],
        );
        $dates = [];
        foreach ($rows as $row) {
            $dates[(int) $row['loan_id']][] = substr((string) $row['occurrence_date'], 0, 10);
        }

        return $dates;
    }

    /**
     * Echeances non archivees de tous les prets de l'utilisateur, par pret, de la plus ancienne a la plus recente.
     *
     * @return array<int, list<BankTransaction>> identifiant du pret => echeances
     */
    public function findInstallmentsByLoan(User $user): array
    {
        $installments = $this->createQueryBuilder('t')
            ->andWhere('t.user = :user')
            ->andWhere('t.loanAccount IS NOT NULL')
            ->andWhere('t.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->orderBy('t.date', 'ASC')
            ->addOrderBy('t.id', 'ASC')
            ->getQuery()
            ->getResult();

        $byLoan = [];
        foreach ($installments as $installment) {
            $byLoan[(int) $installment->getLoanAccount()->getId()][] = $installment;
        }

        return $byLoan;
    }

    /** @return BankTransaction[] echeances non archivees d'un pret, de la plus ancienne a la plus recente */
    public function findInstallmentsForLoan(BankAccount $loan): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.loanAccount = :loan')
            ->andWhere('t.archivedAt IS NULL')
            ->setParameter('loan', $loan)
            ->orderBy('t.date', 'ASC')
            ->addOrderBy('t.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** @return BankTransaction[] toutes les operations rattachees a un pret, archives comprises */
    public function findEverythingForLoan(BankAccount $loan): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.loanAccount = :loan')
            ->setParameter('loan', $loan)
            ->getQuery()
            ->getResult();
    }

    /** Nombre d'operations de findUnverifiedGenerated() (compteur du menu, rubrique Operations). */
    public function countUnverifiedGenerated(User $user): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->join('t.account', 'a')
            ->andWhere('t.user = :user')
            ->andWhere('t.archivedAt IS NULL')
            ->andWhere('a.archivedAt IS NULL')
            ->andWhere('t.status IN (:statuses)')
            ->andWhere('t.verifiedAt IS NULL')
            ->andWhere('t.recurringRule IS NOT NULL OR t.loanAccount IS NOT NULL')
            ->setParameter('user', $user)
            ->setParameter('statuses', $this->realStatuses())
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Operations passees en "reelle" automatiquement (recurrence ou echeance de pret) et pas encore verifiees,
     * de la plus ancienne a la plus recente.
     *
     * @return BankTransaction[]
     */
    public function findUnverifiedGenerated(User $user, ?\DateTimeInterface $before = null, ?int $limit = null): array
    {
        $queryBuilder = $this->createQueryBuilder('t')
            ->join('t.account', 'a')
            ->andWhere('t.user = :user')
            ->andWhere('t.archivedAt IS NULL')
            ->andWhere('a.archivedAt IS NULL')
            ->andWhere('t.status IN (:statuses)')
            ->andWhere('t.verifiedAt IS NULL')
            ->andWhere('t.recurringRule IS NOT NULL OR t.loanAccount IS NOT NULL')
            ->setParameter('user', $user)
            ->setParameter('statuses', $this->realStatuses())
            ->orderBy('t.date', 'ASC')
            ->addOrderBy('t.id', 'ASC');
        if ($before !== null) {
            $queryBuilder->andWhere('t.date <= :before')->setParameter('before', $before->format('Y-m-d'));
        }
        if ($limit !== null) {
            $queryBuilder->setMaxResults($limit);
        }

        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * Date reelle de la prochaine operation prevue de chaque recurrence donnee.
     *
     * @param list<int> $ruleIds
     *
     * @return array<int, string> identifiant de regle => date Y-m-d
     */
    public function nextPlannedDatesForRules(array $ruleIds, \DateTimeInterface $after): array
    {
        if ($ruleIds === []) {
            return [];
        }
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT recurring_rule_id AS rule_id, MIN(transaction_date) AS next_date FROM bank_transaction
             WHERE recurring_rule_id IN (:rules) AND archived_at IS NULL AND status = :status AND transaction_date > :after
             GROUP BY recurring_rule_id',
            ['rules' => $ruleIds, 'status' => BankTransaction::STATUS_PLANNED, 'after' => $after->format('Y-m-d')],
            ['rules' => ArrayParameterType::INTEGER],
        );
        $dates = [];
        foreach ($rows as $row) {
            $dates[(int) $row['rule_id']] = substr((string) $row['next_date'], 0, 10);
        }

        return $dates;
    }

    /**
     * Date reelle de la derniere operation realisee de chaque recurrence donnee, a la date indiquee ou avant.
     *
     * @param list<int> $ruleIds
     *
     * @return array<int, string> identifiant de regle => date Y-m-d
     */
    public function lastRealDatesForRules(array $ruleIds, \DateTimeInterface $until): array
    {
        if ($ruleIds === []) {
            return [];
        }
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT recurring_rule_id AS rule_id, MAX(transaction_date) AS last_date FROM bank_transaction
             WHERE recurring_rule_id IN (:rules) AND archived_at IS NULL AND status IN (:statuses) AND transaction_date <= :until
             GROUP BY recurring_rule_id',
            ['rules' => $ruleIds, 'statuses' => $this->realStatuses(), 'until' => $until->format('Y-m-d')],
            ['rules' => ArrayParameterType::INTEGER, 'statuses' => ArrayParameterType::STRING],
        );
        $dates = [];
        foreach ($rows as $row) {
            $dates[(int) $row['rule_id']] = substr((string) $row['last_date'], 0, 10);
        }

        return $dates;
    }

    /**
     * Derniere operation realisee de chaque recurrence donnee: date et montant.
     *
     * @param list<int> $ruleIds
     *
     * @return array<int, array{date: \DateTimeImmutable, amount: float}>
     */
    public function lastRealAmountsForRules(array $ruleIds): array
    {
        if ($ruleIds === []) {
            return [];
        }
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT t.recurring_rule_id AS rule_id, t.transaction_date AS day, CAST(t.amount AS REAL) AS amount
             FROM bank_transaction t
             WHERE t.recurring_rule_id IN (:rules) AND t.archived_at IS NULL AND t.status IN (:statuses)
               AND t.transaction_date = (
                   SELECT MAX(u.transaction_date) FROM bank_transaction u
                   WHERE u.recurring_rule_id = t.recurring_rule_id AND u.archived_at IS NULL AND u.status IN (:statuses)
               )',
            ['rules' => $ruleIds, 'statuses' => $this->realStatuses()],
            ['rules' => ArrayParameterType::INTEGER, 'statuses' => ArrayParameterType::STRING],
        );
        $last = [];
        foreach ($rows as $row) {
            $last[(int) $row['rule_id']] = ['date' => new \DateTimeImmutable(substr((string) $row['day'], 0, 10)), 'amount' => round((float) $row['amount'], 2)];
        }

        return $last;
    }

    /** @return BankTransaction[] plus grosses depenses realisees de la periode, virements internes exclus */
    public function findLargestExpenses(User $user, \DateTimeInterface $from, \DateTimeInterface $to, int $limit): array
    {
        return $this->createQueryBuilder('t')
            ->join('t.account', 'a')
            ->andWhere('t.user = :user')
            ->andWhere('t.archivedAt IS NULL')
            ->andWhere('a.archivedAt IS NULL')
            ->andWhere('t.status IN (:statuses)')
            ->andWhere('t.type = :type')
            ->andWhere('t.date BETWEEN :fromDate AND :toDate')
            ->setParameter('user', $user)
            ->setParameter('statuses', $this->realStatuses())
            ->setParameter('type', BankTransaction::TYPE_EXPENSE)
            ->setParameter('fromDate', $from->format('Y-m-d'))
            ->setParameter('toDate', $to->format('Y-m-d'))
            ->orderBy('t.amount', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /** @return BankTransaction[] operations prevues non archivees, sur comptes actifs, entre deux dates incluses */
    public function findPlannedBetween(User $user, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return $this->createQueryBuilder('t')
            ->join('t.account', 'a')
            ->andWhere('t.user = :user')
            ->andWhere('t.archivedAt IS NULL')
            ->andWhere('a.archivedAt IS NULL')
            ->andWhere('t.status = :status')
            ->andWhere('t.date BETWEEN :fromDate AND :toDate')
            ->setParameter('user', $user)
            ->setParameter('status', BankTransaction::STATUS_PLANNED)
            ->setParameter('fromDate', $from->format('Y-m-d'))
            ->setParameter('toDate', $to->format('Y-m-d'))
            ->orderBy('t.date', 'ASC')
            ->addOrderBy('t.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Operations liees a une charge anticipee (reservations et depenses rattachees), non archivees, sur comptes actifs.
     * Periodes (AAAA-MM) bornees si demande.
     *
     * @return list<BankTransaction>
     */
    public function findAnticipatedLinked(User $user, ?string $fromPeriod = null, ?string $toPeriod = null): array
    {
        $qb = $this->createQueryBuilder('t')
            ->join('t.account', 'a')
            ->andWhere('t.user = :user')
            ->andWhere('t.archivedAt IS NULL')
            ->andWhere('a.archivedAt IS NULL')
            ->andWhere('t.anticipatedCharge IS NOT NULL')
            ->setParameter('user', $user)
            ->orderBy('t.date', 'ASC')
            ->addOrderBy('t.id', 'ASC');
        if ($fromPeriod !== null) {
            $qb->andWhere('t.anticipatedPeriod >= :fromPeriod')->setParameter('fromPeriod', $fromPeriod);
        }
        if ($toPeriod !== null) {
            $qb->andWhere('t.anticipatedPeriod <= :toPeriod')->setParameter('toPeriod', $toPeriod);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Reservations des charges anticipees (prevues, origine « anticipated »), comptes archives compris.
     *
     * @return list<BankTransaction>
     */
    public function findAnticipatedReservations(User $user): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.user = :user')
            ->andWhere('t.archivedAt IS NULL')
            ->andWhere('t.anticipatedCharge IS NOT NULL')
            ->andWhere('t.source = :source')
            ->andWhere('t.status = :status')
            ->setParameter('user', $user)
            ->setParameter('source', BankTransaction::SOURCE_ANTICIPATED)
            ->setParameter('status', BankTransaction::STATUS_PLANNED)
            ->getQuery()
            ->getResult();
    }

    /** Date de la plus ancienne operation reelle (non archivee) de l'utilisateur, ou null s'il n'en a pas. */
    public function firstRealDate(User $user): ?\DateTimeImmutable
    {
        $date = $this->createQueryBuilder('t')
            ->select('MIN(t.date)')
            ->andWhere('t.user = :user')->andWhere('t.archivedAt IS NULL')->andWhere('t.status = :status')
            ->setParameter('user', $user)->setParameter('status', BankTransaction::STATUS_REAL)
            ->getQuery()->getSingleScalarResult();

        return is_string($date) && $date !== '' ? new \DateTimeImmutable(substr($date, 0, 10)) : null;
    }

    /** Vrai si l'operation porte une ventilation, une piece jointe ou un ticket de courses. */
    public function hasDependents(BankTransaction $transaction): bool
    {
        if ($transaction->getId() === null) {
            return false;
        }

        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT (SELECT COUNT(*) FROM bank_transaction_split WHERE transaction_id = :id)
                  + (SELECT COUNT(*) FROM bank_attachment WHERE transaction_id = :id)
                  + (SELECT COUNT(*) FROM course_receipt_payment WHERE bank_transaction_id = :id)',
            ['id' => $transaction->getId()],
        ) > 0;
    }

    public function countForAccount(BankAccount $account): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->andWhere('t.account = :account')
            ->setParameter('account', $account)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** @return list<string> */
    private function realStatuses(): array
    {
        return [BankTransaction::STATUS_REAL];
    }

    private function accountListQuery(BankAccount $account, BankTransactionListCriteria $criteria, bool $planned): QueryBuilder
    {
        $queryBuilder = $this->createQueryBuilder('t')
            ->leftJoin('t.category', 'category')
            ->andWhere('t.account = :listAccount')
            ->andWhere('t.archivedAt IS NULL')
            ->setParameter('listAccount', $account);

        return $this->applyListCriteria($queryBuilder, $criteria, $planned ? BankTransactionListCriteria::STATUS_PLANNED : BankTransactionListCriteria::STATUS_REAL, !$planned);
    }

    private function userListQuery(User $user, BankTransactionListCriteria $criteria): QueryBuilder
    {
        $queryBuilder = $this->createQueryBuilder('t')
            ->innerJoin('t.account', 'listAccountEntity')
            ->leftJoin('t.category', 'category')
            ->andWhere('t.user = :listUser')
            ->andWhere('t.archivedAt IS NULL')
            ->andWhere('listAccountEntity.archivedAt IS NULL')
            ->setParameter('listUser', $user);
        if ($criteria->account !== null) {
            $queryBuilder->andWhere('t.account = :listAccount')->setParameter('listAccount', $criteria->account);
        }

        return $this->applyListCriteria($queryBuilder, $criteria, $criteria->status, true);
    }

    private function applyListCriteria(QueryBuilder $queryBuilder, BankTransactionListCriteria $criteria, ?string $status, bool $applyDates): QueryBuilder
    {
        if ($status === BankTransactionListCriteria::STATUS_PLANNED) {
            $queryBuilder
                ->andWhere('t.status = :listStatus')
                ->setParameter('listStatus', BankTransaction::STATUS_PLANNED);
        } elseif ($status === BankTransactionListCriteria::STATUS_REAL) {
            $queryBuilder
                ->andWhere('t.status IN (:listStatuses)')
                ->setParameter('listStatuses', $this->realStatuses());
        }

        if ($criteria->from !== null && $applyDates) {
            $queryBuilder
                ->andWhere('t.date >= :listFrom')
                ->setParameter('listFrom', $criteria->from->format('Y-m-d'));
        }
        if ($criteria->to !== null && $applyDates) {
            $queryBuilder
                ->andWhere('t.date <= :listTo')
                ->setParameter('listTo', $criteria->to->format('Y-m-d'));
        }
        if ($criteria->category !== null) {
            $queryBuilder
                ->andWhere('t.category = :listCategory')
                ->setParameter('listCategory', $criteria->category);
        }
        if ($criteria->type !== null) {
            $queryBuilder
                ->andWhere('t.type = :listType')
                ->setParameter('listType', $criteria->type);
        }
        if ($criteria->uncategorized) {
            $queryBuilder->andWhere('t.category IS NULL');
        }
        if ($criteria->member === 0) {
            $queryBuilder->andWhere('t.member IS NULL');
        } elseif ($criteria->member !== null) {
            $queryBuilder->andWhere('IDENTITY(t.member) = :listMember')->setParameter('listMember', $criteria->member);
        }
        if ($status !== BankTransactionListCriteria::STATUS_PLANNED && $criteria->verified !== null) {
            $queryBuilder
                ->andWhere($criteria->verified ? 't.verifiedAt IS NOT NULL' : 't.verifiedAt IS NULL')
                ->andWhere('t.status IN (:verifiableStatuses)')
                ->setParameter('verifiableStatuses', $this->realStatuses());
        }

        $direction = strtoupper($criteria->direction) === 'ASC' ? 'ASC' : 'DESC';
        $sortField = match ($criteria->sort) {
            'amount' => 't.amount',
            'category' => 'category.name',
            default => 't.date',
        };
        $queryBuilder->orderBy($sortField, $direction);
        if ($sortField !== 't.date') {
            $queryBuilder->addOrderBy('t.date', 'DESC');
        }
        $queryBuilder->addOrderBy('t.id', $direction);

        return $queryBuilder;
    }

    /**
     * Toutes les operations de la liste "Operations" pour les filtres donnes, sans pagination.
     * Sert a la recherche par libelle: les libelles sont chiffres, le tri se fait donc en memoire.
     *
     * @return list<BankTransaction>
     */
    public function findAllForUser(User $user, BankTransactionListCriteria $criteria): array
    {
        return $this->userListQuery($user, $criteria)->getQuery()->getResult();
    }

    /**
     * @param list<string> $publicIds
     *
     * @return list<BankTransaction> operations non archivees de l'utilisateur, dans l'ordre chronologique
     */
    public function findByPublicIds(User $user, array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }

        return $this->createQueryBuilder('t')
            ->andWhere('t.user = :user')->andWhere('t.archivedAt IS NULL')->andWhere('t.publicId IN (:ids)')
            ->setParameter('user', $user)->setParameter('ids', $publicIds)
            ->orderBy('t.date', 'ASC')->addOrderBy('t.id', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * Operations saisies ou importees (hors virements, recurrences et echeances de pret), les plus recentes
     * en premier: la matiere des suggestions de saisie.
     *
     * @return list<BankTransaction>
     */
    public function findForSuggestions(User $user, \DateTimeInterface $since, int $limit = 3000): array
    {
        return $this->createQueryBuilder('t')
            ->leftJoin('t.category', 'category')->addSelect('category')
            ->andWhere('t.user = :user')->andWhere('t.archivedAt IS NULL')
            ->andWhere('t.type IN (:types)')->andWhere('t.recurringRule IS NULL')->andWhere('t.loanAccount IS NULL')
            ->andWhere('t.date >= :since')
            ->setParameter('user', $user)
            ->setParameter('types', [BankTransaction::TYPE_INCOME, BankTransaction::TYPE_EXPENSE])
            ->setParameter('since', $since->format('Y-m-d'))
            ->orderBy('t.date', 'DESC')->addOrderBy('t.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()->getResult();
    }

    /** @return list<BankTransaction> operations realisees non verifiees d'un compte jusqu'a une date incluse */
    public function findUnverifiedForAccountUntil(BankAccount $account, \DateTimeInterface $until): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.account = :account')->andWhere('t.archivedAt IS NULL')
            ->andWhere('t.status = :status')->andWhere('t.verifiedAt IS NULL')->andWhere('t.date <= :until')
            ->setParameter('account', $account)->setParameter('status', BankTransaction::STATUS_REAL)
            ->setParameter('until', $until->format('Y-m-d'))
            ->orderBy('t.date', 'ASC')->addOrderBy('t.id', 'ASC')
            ->getQuery()->getResult();
    }

    /** Somme des operations realisees d'un compte jusqu'a une date incluse. */
    public function sumRealForAccountUntil(BankAccount $account, \DateTimeInterface $until): float
    {
        return round((float) $this->createQueryBuilder('t')
            ->select('COALESCE(SUM(t.amount), 0)')
            ->andWhere('t.account = :account')->andWhere('t.archivedAt IS NULL')
            ->andWhere('t.status = :status')->andWhere('t.date <= :until')
            ->setParameter('account', $account)->setParameter('status', BankTransaction::STATUS_REAL)
            ->setParameter('until', $until->format('Y-m-d'))
            ->getQuery()->getSingleScalarResult(), 2);
    }

    /** Total (en valeur absolue) des occurrences realisees d'une recurrence. */
    public function sumRealForRule(BankRecurringRule $rule): float
    {
        return round(abs((float) $this->createQueryBuilder('t')
            ->select('COALESCE(SUM(t.amount), 0)')
            ->andWhere('t.recurringRule = :rule')->andWhere('t.archivedAt IS NULL')->andWhere('t.status = :status')
            ->setParameter('rule', $rule)->setParameter('status', BankTransaction::STATUS_REAL)
            ->getQuery()->getSingleScalarResult()), 2);
    }

    /**
     * Operations d'un compte proches d'une date (fenetre en jours), realisees ou prevues, pour rapprocher
     * une ligne venue de la banque d'une operation deja connue.
     *
     * @return list<BankTransaction>
     */
    public function findAroundForAccount(BankAccount $account, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.account = :account')->andWhere('t.archivedAt IS NULL')
            ->andWhere('t.date BETWEEN :from AND :to')
            ->setParameter('account', $account)
            ->setParameter('from', $from->format('Y-m-d'))->setParameter('to', $to->format('Y-m-d'))
            ->orderBy('t.date', 'ASC')->addOrderBy('t.id', 'ASC')
            ->getQuery()->getResult();
    }

    /** @return list<BankTransaction> operations non archivees (hors virements) d'une categorie, les plus recentes en premier */
    public function findConvertibleForCategory(User $user, BankCategory $category): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.user = :user')->andWhere('t.archivedAt IS NULL')->andWhere('t.category = :category')
            ->andWhere('t.type IN (:types)')->andWhere('t.loanAccount IS NULL')
            ->setParameter('user', $user)->setParameter('category', $category)
            ->setParameter('types', [BankTransaction::TYPE_INCOME, BankTransaction::TYPE_EXPENSE])
            ->orderBy('t.date', 'DESC')->addOrderBy('t.id', 'DESC')
            ->getQuery()->getResult();
    }

    /** @return list<BankTransaction> dernier virement interne sortant saisi, ou liste vide */
    public function findLastTransferOut(User $user): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.user = :user')->andWhere('t.archivedAt IS NULL')->andWhere('t.type = :type')->andWhere('t.recurringRule IS NULL')
            ->setParameter('user', $user)->setParameter('type', BankTransaction::TYPE_TRANSFER_OUT)
            ->orderBy('t.id', 'DESC')->setMaxResults(1)
            ->getQuery()->getResult();
    }

    /**
     * Occurrences de recurrences d'entree entre deux dates incluses, non archivees, ni importees.
     *
     * @return list<BankTransaction>
     */
    public function findRecurringIncomeBetween(User $user, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return $this->createQueryBuilder('t')
            ->innerJoin('t.recurringRule', 'rule')
            ->andWhere('t.user = :user')->andWhere('t.archivedAt IS NULL')->andWhere('t.importHash IS NULL')
            ->andWhere('t.date BETWEEN :from AND :to')->andWhere('rule.transferAccount IS NULL')
            ->setParameter('user', $user)->setParameter('from', $from->format('Y-m-d'))->setParameter('to', $to->format('Y-m-d'))
            ->orderBy('t.date', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * Dates des salaires de reference realises: chacune ouvre une periode de vie "de paie a paie".
     * Deux salaires tombes a moins de quinze jours d'ecart appartiennent a la meme periode.
     *
     * @return list<string> dates Y-m-d, triees
     */
    public function salaryPeriodStarts(User $user): array
    {
        $rows = $this->createQueryBuilder('t')
            ->select('t.date AS day')
            ->innerJoin('t.recurringRule', 'rule')
            ->andWhere('t.user = :user')->andWhere('t.archivedAt IS NULL')->andWhere('t.status = :status')
            ->andWhere('rule.isSalaryReference = true')
            ->setParameter('user', $user)->setParameter('status', BankTransaction::STATUS_REAL)
            ->orderBy('t.date', 'ASC')
            ->getQuery()->getArrayResult();
        $starts = [];
        $previous = null;
        foreach ($rows as $row) {
            $day = \DateTimeImmutable::createFromInterface($row['day'])->setTime(0, 0);
            if ($previous !== null && $previous->diff($day)->days < 15) {
                continue;
            }
            $starts[] = $day->format('Y-m-d');
            $previous = $day;
        }

        return $starts;
    }
}
