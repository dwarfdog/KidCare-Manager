<?php

namespace App\Service\Course;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptPayment;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\BankCategoryRepository;
use App\Repository\BankTransactionSplitRepository;
use App\Service\BankAuditLogger;
use App\Service\BankEncryptionService;
use App\Service\BankTransactionManager;
use App\Service\BankTransactionSplitManager;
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
    public const RELEASE_REMOVED = 'removed';
    public const RELEASE_ARCHIVED = 'archived';
    public const RELEASE_DETACHED = 'detached';
    public const RELEASE_KEPT = 'kept';

    public function __construct(
        private readonly CourseBankMatcher $matcher,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankAuditLogger $auditLogger,
        private readonly BankTransactionSplitRepository $splits,
        private readonly BankTransactionSplitManager $splitManager,
        private readonly BankCategoryRepository $categories,
        private readonly BankTransactionManager $transactionManager,
    ) {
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
            $transaction->setCategory($shares[0]['category']);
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
        $transaction->setCategory($shares[0]['category']);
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
        if ($this->matcher->isFrozen($transaction) || $transaction->isArchived()) {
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
