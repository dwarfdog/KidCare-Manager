<?php

namespace App\Service\Course;

use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\User;
use App\Repository\CourseReceiptLineRepository;
use App\Repository\CourseReceiptRepository;

/**
 * Ce qui suit un changement de classement: quand un produit change de famille, ses lignes des tickets
 * confirmes suivent et la repartition de leurs operations dans la Banque est refaite; quand le
 * rattachement des familles aux categories de la Banque change, la repartition de tous les tickets l'est.
 * Sorti de CourseReceiptReviewService.
 */
final class CourseProductCategoryFollower
{
    /** @var list<string> tickets que la Banque a refuse de repartir, a montrer apres reapplyAllCategories() */
    private array $notices = [];

    public function __construct(
        private readonly CourseBankDistribution $distribution,
        private readonly CourseReceiptLineRepository $lineRepository,
        private readonly CourseReceiptRepository $receiptRepository,
        private readonly CourseAuditLogger $auditLogger,
    ) {
    }

    /** @return list<string> */
    public function notices(): array
    {
        return $this->notices;
    }

    /**
     * Un produit a change de categorie: ses lignes des tickets confirmes suivent (celles qui portaient
     * encore l'ancienne categorie; une ligne classee autrement a la main est gardee), et la repartition
     * des operations de ces tickets est refaite. Sans cela, une depense rangee dans "A classer" y
     * resterait dans la Banque meme une fois le produit classe.
     *
     * @param list<array{product: CourseProduct, from: ?CourseCategory}> $changes produits deja reclasses, avec leur categorie d'avant
     * @return array{lines: int, receipts: int, failed: int, reason: ?string} lignes reclassees, tickets dont la repartition a ete refaite, tickets que la Banque a refuse de repartir (laisses comme avant) et la raison du premier refus
     */
    public function followProductCategories(User $user, array $changes): array
    {
        $from = [];
        $products = [];
        foreach ($changes as $change) {
            if ($change['product']->getId() !== null && $change['product']->getCategory() !== null && $change['product']->getCategory() !== $change['from']) {
                $from[$change['product']->getId()] = $change['from'];
                $products[] = $change['product'];
            }
        }
        if ($products === []) {
            return ['lines' => 0, 'receipts' => 0, 'failed' => 0, 'reason' => null];
        }

        /** @var array<int, array{receipt: CourseReceipt, lines: list<array{0: CourseReceiptLine, 1: ?CourseCategory}>}> $touched */
        $touched = [];
        foreach ($this->lineRepository->findConfirmedForProducts($user, $products) as $line) {
            $product = $line->getProduct();
            $receipt = $line->getReceipt();
            if ($product === null || $receipt === null || $line->getCategory() !== $from[$product->getId()]) {
                continue;
            }
            $touched[spl_object_id($receipt)] ??= ['receipt' => $receipt, 'lines' => []];
            $touched[spl_object_id($receipt)]['lines'][] = [$line, $line->getCategory()];
            $line->setCategory($product->getCategory());
        }
        $lines = 0;
        $receipts = 0;
        $failed = 0;
        $reason = null;
        foreach ($touched as $entry) {
            try {
                $this->distribution->reapplyCategories($user, $entry['receipt']);
                $lines += count($entry['lines']);
                ++$receipts;
            } catch (\InvalidArgumentException|\DomainException $exception) {
                // La Banque refuse cette repartition (categorie archivee, operation archivee): les lignes de ce
                // ticket gardent leur famille d'avant, pour que le ticket et son operation disent la meme chose.
                foreach ($entry['lines'] as [$line, $previous]) {
                    $line->setCategory($previous);
                }
                try {
                    $this->distribution->reapplyCategories($user, $entry['receipt']);
                } catch (\InvalidArgumentException|\DomainException) {
                    // Deja refusee avant ce changement: rien de plus a rendre.
                }
                ++$failed;
                $reason ??= $exception->getMessage();
            }
        }
        if ($lines > 0) {
            $this->auditLogger->record($user, 'courses.product.recategorize', 'course_product', $products[0]->getPublicId(), ['products' => count($products), 'lines' => $lines, 'receipts' => $receipts]);
        }

        return ['lines' => $lines, 'receipts' => $receipts, 'failed' => $failed, 'reason' => $reason];
    }

    /**
     * Refait la repartition par categorie des operations de tous les tickets confirmes. A appeler quand
     * le rattachement des categories de Courses a celles de la Banque a change
     * (app:courses:remap-categories): sans cela, les operations deja ecrites gardaient l'ancienne categorie.
     *
     * @return int nombre de tickets dont la repartition a ete refaite; ceux que la Banque a refuses sont dans notices()
     */
    public function reapplyAllCategories(User $user): int
    {
        $this->notices = [];
        $count = 0;
        $offset = 0;
        do {
            $receipts = $this->receiptRepository->findConfirmedForUser($user, 200, $offset);
            foreach ($receipts as $receipt) {
                foreach ($receipt->getPayments() as $payment) {
                    if ($payment->getBankTransaction() !== null && !$payment->getBankTransaction()->isArchived()) {
                        try {
                            $this->distribution->reapplyCategories($user, $receipt);
                            ++$count;
                        } catch (\InvalidArgumentException|\DomainException $exception) {
                            // Un ticket que la Banque refuse de repartir n'arrete pas les autres: il est signale.
                            $this->notices[] = sprintf('Ticket du %s (%s €) : répartition laissée telle quelle dans la Banque. %s', $receipt->getPurchaseDate()?->format('d/m/Y') ?? '?', number_format($receipt->getTotalAmount(), 2, ',', ' '), $exception->getMessage());
                        }
                        break;
                    }
                }
            }
            $offset += 200;
        } while (count($receipts) === 200);

        return $count;
    }
}
