<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\User;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * La consigne des articles: ce que les tickets laissent penser (proposals()), et le prix consigne comprise d'un article
 * dont la consigne est renseignee (withDeposit()). Les comparaisons, elles, restent toujours hors consigne.
 *
 * Une proposition n'est qu'un indice: une ligne de consigne qui suit aussitot celle d'un article, en meme quantite (ou
 * une par unite du paquet: 6 consignes sous un pack de 6). Elle est montree a cote du champ, jamais enregistree seule;
 * un article dont la consigne est deja renseignee (0 = pas de consigne) n'est pas propose.
 */
final class CourseDeposits
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    /**
     * Ce que les tickets confirmes proposent, article par article, l'achat le plus recent d'abord.
     *
     * @return array<int, array{product: CourseProduct, amount: float, date: \DateTimeInterface, store: string, receipt: string, line: string, paid: float, same: int, other: int}>
     *                                                                                                                                                                         par numero d'article; amount: pour un article achete; paid: prix paye d'un article, hors consigne; same et other: achats qui donnent ce montant, un autre montant
     */
    public function proposals(User $user): array
    {
        $manager = $this->entityManager;
        $ids = array_column($manager->createQuery(sprintf('SELECT DISTINCT r.id FROM %s l JOIN l.receipt r WHERE l.user = :user AND l.kind = :kind AND l.lineTotal > 0 AND r.status = :status AND r.archivedAt IS NULL AND r.purchaseDate IS NOT NULL', CourseReceiptLine::class))
            ->setParameter('user', $user)->setParameter('kind', CourseReceiptLine::KIND_DEPOSIT)->setParameter('status', CourseReceipt::STATUS_CONFIRMED)->getArrayResult(), 'id');
        if ($ids === []) {
            return [];
        }
        /** @var list<CourseReceiptLine> $lines */
        $lines = $manager->createQuery(sprintf('SELECT l, r, s, p FROM %s l JOIN l.receipt r LEFT JOIN r.store s LEFT JOIN l.product p WHERE r.id IN (:ids) ORDER BY r.purchaseDate DESC, r.id DESC, l.id ASC', CourseReceiptLine::class))
            ->setParameter('ids', $ids)->getResult();
        $paid = static fn (?CourseReceiptLine $line): bool => $line !== null && $line->getKind() === CourseReceiptLine::KIND_DEPOSIT && $line->getLineTotal() > 0;
        $found = [];
        foreach ($lines as $index => $line) {
            $product = $line->getProduct();
            $deposit = $lines[$index + 1] ?? null;
            $after = $lines[$index + 2] ?? null;
            if ($line->getKind() !== CourseReceiptLine::KIND_PRODUCT || $product === null || $product->isArchived() || $product->isDepositByUser() || $line->getUnit() !== CourseProduct::UNIT_PIECE
                || !$paid($deposit) || $deposit->getReceipt() !== $line->getReceipt()
                // Deux consignes de suite (bouteilles et casier): rien ne dit laquelle est celle de l'article.
                || ($paid($after) && $after->getReceipt() === $line->getReceipt())) {
                continue;
            }
            $bought = $line->getQuantity();
            $count = $product->getUnitCount();
            $same = static fn (float $a, float $b): bool => abs($a - $b) < 0.0005;
            if ($bought <= 0 || (!$same($deposit->getQuantity(), $bought) && !($count !== null && $count > 1 && $same($deposit->getQuantity(), $bought * $count)))) {
                continue;
            }
            $amount = round($deposit->getLineTotal() / $bought, 2);
            if ($amount < 0.01) {
                continue;
            }
            $id = (int) $product->getId();
            if (isset($found[$id])) {
                ++$found[$id][$same($found[$id]['amount'], $amount) ? 'same' : 'other'];
                continue;
            }
            $receipt = $line->getReceipt();
            $store = $receipt?->getStore();
            $found[$id] = [
                'product' => $product,
                'amount' => $amount,
                'date' => $receipt?->getPurchaseDate() ?? new \DateTime(),
                'store' => $store !== null ? (string) $this->encryption->decrypt($store->getEncryptedName()) : 'magasin inconnu',
                'receipt' => (string) $receipt?->getPublicId(),
                'line' => (string) $this->encryption->decrypt($deposit->getEncryptedRawLabel()),
                'paid' => round($line->getPaidAmount() / $bought, 2),
                'same' => 1,
                'other' => 0,
            ];
        }

        return $found;
    }

    /** @return array<string, mixed>|null ce que les tickets proposent pour cet article, ou null */
    public function proposal(CourseProduct $product): ?array
    {
        $user = $product->getUser();

        return $user !== null && $product->getId() !== null ? ($this->proposals($user)[$product->getId()] ?? null) : null;
    }

    /**
     * Le prix d'un article consigne comprise, dans l'unite de comparaison de son type (ou au paquet), ou null: consigne
     * inconnue ou nulle, ou article vendu au poids.
     *
     * @param array<string, mixed> $price prix connu de l'article (CourseCatalog)
     */
    public static function withDeposit(array $price, CourseProduct $product, ?string $unit, ?string $label): ?string
    {
        $deposit = $product->getDepositAmount();
        if ($deposit === null || $deposit < 0.005 || $price['unit'] !== CourseProduct::UNIT_PIECE) {
            return null;
        }
        $full = (float) $price['unitPrice'] + $deposit;
        // Un prix montre tel que vendu le reste, consigne comprise.
        $compare = $price['compare'] !== null && $price['compare']['unit'] !== CourseProduct::UNIT_PIECE ? CourseUnits::compare($full, $price['unit'], $price['content'], $price['count'], $unit, $label) : null;

        return $compare !== null ? CourseUnits::price($compare['price'], $compare['label']) : CourseUnits::unitPrice($full, CourseProduct::UNIT_PIECE);
    }
}
