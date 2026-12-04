<?php

namespace App\Service\Course;

use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\CourseCategory;
use App\Entity\CourseReceipt;
use App\Entity\User;
use App\Repository\BankCategoryRepository;
use App\Repository\CourseReceiptPaymentRepository;

/**
 * Repartition de la depense d'un ticket entre les categories de la Banque: ce que chaque famille des
 * Courses pese dans le ticket (categoryTotals), le controle fait avant d'ecrire (assertSplittable), et
 * l'ecriture de la repartition sur une operation (applyCategoriesOf), y compris quand elle est partagee
 * par plusieurs tickets. Sorti de CourseReceiptReviewService, qui valide et ecrit le ticket lui-meme.
 */
final class CourseBankDistribution
{
    public function __construct(
        private readonly CourseReceiptPaymentRepository $paymentRepository,
        private readonly BankCategoryRepository $bankCategoryRepository,
        private readonly CourseBankBridge $bankBridge,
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
     * Une depense ne se ventile pas sur une categorie archivee de la Banque. Le refus est dit ici, avant
     * d'avoir rien ecrit, en nommant la famille en cause: sans cela il tombait au moment d'ecrire la
     * repartition, apres le remplacement des lignes et des paiements, et le ticket restait a moitie ecrit.
     * Un ticket d'une seule famille sur une operation qu'il porte seul n'est pas ventile: il n'est pas concerne.
     *
     * @param list<array{kind:string, category:?CourseCategory, paid:float}>                                                $lines
     * @param list<array{category: BankCategory, cents: int}>                                                               $totals
     * @param list<array{kind:string, amount:float, account:?\App\Entity\BankAccount, operation:?BankTransaction, isNew:bool}> $payments
     */
    public function assertSplittable(User $user, CourseReceipt $receipt, array $lines, array $totals, array $payments): void
    {
        $archived = [];
        foreach ($totals as $total) {
            if ($total['category']->isArchived()) {
                $archived[$total['category']->getPublicId()] = true;
            }
        }
        if ($archived === []) {
            return;
        }
        $inBank = false;
        $shared = false;
        foreach ($payments as $payment) {
            $inBank = $inBank || $payment['account'] !== null;
            $shared = $shared || ($payment['operation'] !== null && $this->paymentRepository->findForTransaction($user, $payment['operation'], $receipt) !== []);
        }
        if (!$inBank || (count($totals) < 2 && !$shared)) {
            return;
        }
        foreach ($lines as $line) {
            $parent = $line['category']?->getParentCategory();
            if ($parent !== null && isset($archived[$parent->getPublicId()])) {
                throw new \InvalidArgumentException(sprintf('La famille « %s » est rattachée à la catégorie « %s » de la Banque, qui est archivée : la dépense de ce ticket ne peut pas y être répartie. Rattachez cette famille à une catégorie active de la Banque (écran des familles des Courses), puis confirmez à nouveau.', (string) $line['category']?->getName(), $parent->getName()));
            }
        }
    }

    /**
     * Ecrit sur une operation la repartition par categorie de tous les tickets qui la portent: chaque
     * paiement y apporte les categories de son ticket, au prorata; ce qu'aucun ticket ne porte encore
     * (operation partagee dont un ticket n'est pas confirme) garde la categorie que l'operation avait.
     *
     * @param bool $withReceipt faux quand ce ticket quitte l'operation: seuls les autres comptent
     * @return int nombre de paiements pris en compte
     */
    public function applyCategoriesOf(User $user, BankTransaction $transaction, CourseReceipt $receipt, bool $withReceipt): int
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
            return 0;
        }

        $operationCents = (int) round($transaction->getAbsoluteAmount() * 100);
        $fallback = $this->bankCategoryRepository->findOneByName($user, 'Alimentation');
        $byCategory = [];
        $add = static function (?BankCategory $category, int $cents) use (&$byCategory): void {
            if ($category === null || $cents <= 0) {
                return;
            }
            $byCategory[$category->getPublicId()] ??= ['category' => $category, 'cents' => 0];
            $byCategory[$category->getPublicId()]['cents'] += $cents;
        };
        $covered = 0;
        $state = null;
        foreach ($payments as $payment) {
            $owner = $payment->getReceipt();
            if ($owner === null) {
                continue;
            }
            $state ??= $payment->isAttachedExisting() ? $payment->getPreviousState() : null;
            // Un ticket seul sur son operation la couvre en entier, comme avant; sinon chacun sa part.
            $cents = count($payments) === 1 && $payment->getAmount() >= $transaction->getAbsoluteAmount() - 0.005
                ? $operationCents
                : min((int) round($payment->getAmount() * 100), $operationCents - $covered);
            $lines = [];
            foreach ($owner->getLines() as $line) {
                $lines[] = ['kind' => $line->getKind(), 'category' => $line->getCategory(), 'paid' => $line->getPaidAmount()];
            }
            $shares = $this->allocate($this->categoryTotals($lines, $owner->getTotalAmount()), $cents);
            if ($shares === []) {
                $add($fallback, $cents);
            }
            foreach ($shares as $share) {
                $add($share['category'], $share['cents']);
            }
            $covered += $cents;
        }
        // Le reste, que personne ne porte encore, garde la categorie d'avant le premier rattachement.
        if ($covered < $operationCents) {
            $before = is_string($state['category'] ?? null) ? $this->bankCategoryRepository->findOneForUserByPublicId($user, $state['category']) : null;
            $add($before ?? $transaction->getCategory() ?? $fallback, $operationCents - $covered);
        }
        $this->bankBridge->applyCategories($user, $transaction, array_map(static fn (array $entry): array => ['category' => $entry['category'], 'amount' => $entry['cents'] / 100], array_values($byCategory)));

        return count($payments);
    }

    /** Refait la repartition par categorie des operations d'un ticket confirme, d'apres ses lignes. */
    public function reapplyCategories(User $user, CourseReceipt $receipt): void
    {
        foreach ($receipt->getPayments() as $payment) {
            $transaction = $payment->getBankTransaction();
            if ($transaction !== null && !$transaction->isArchived()) {
                $this->applyCategoriesOf($user, $transaction, $receipt, true);
            }
        }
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
