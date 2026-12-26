<?php

namespace App\Repository;

use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseReceiptLine> */
class CourseReceiptLineRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseReceiptLine::class);
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?CourseReceiptLine
    {
        return $this->createQueryBuilder('l')
            ->andWhere('l.user = :user')
            ->andWhere('l.publicId = :publicId')
            ->setParameter('user', $user)
            ->setParameter('publicId', $publicId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Total des consignes payees sur ces tickets; une consigne rendue (montant negatif) ne s'en retranche pas.
     *
     * @param CourseReceipt[] $receipts
     */
    public function sumPaidDeposits(User $user, array $receipts): float
    {
        if ($receipts === []) {
            return 0.0;
        }

        return round((float) $this->createQueryBuilder('l')
            ->select('COALESCE(SUM(l.lineTotal - l.discountAmount), 0)')
            ->andWhere('l.user = :user')
            ->andWhere('l.receipt IN (:receipts)')
            ->andWhere('l.kind = :kind')
            ->andWhere('l.lineTotal > 0')
            ->setParameter('user', $user)
            ->setParameter('receipts', $receipts)
            ->setParameter('kind', CourseReceiptLine::KIND_DEPOSIT)
            ->getQuery()
            ->getSingleScalarResult(), 2);
    }

    /** @return CourseReceiptLine[] */
    public function findForReceipt(CourseReceipt $receipt): array
    {
        return $this->createQueryBuilder('l')
            ->andWhere('l.receipt = :receipt')
            ->setParameter('receipt', $receipt)
            ->orderBy('l.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Lit en une requete les produits (avec leur nom usuel) et les familles des lignes d'un ticket: la page
     * du ticket les affiche tous, sans une requete par produit.
     */
    public function loadProducts(CourseReceipt $receipt): void
    {
        $this->createQueryBuilder('l')
            ->addSelect('p', 'g', 'c')
            ->leftJoin('l.product', 'p')
            ->leftJoin('p.group', 'g')
            ->leftJoin('l.category', 'c')
            ->andWhere('l.receipt = :receipt')
            ->setParameter('receipt', $receipt)
            ->getQuery()
            ->getResult();
    }

    /**
     * Toutes les lignes des tickets confirmes (non archives) de l'utilisateur, avec le ticket/magasin/produit
     * charges en une seule requete pour l'agregation en PHP (evolution/comparatif de prix, statistiques).
     *
     * @return CourseReceiptLine[]
     */
    public function findConfirmedForUser(User $user): array
    {
        return $this->createQueryBuilder('l')
            ->select('l', 'r', 's', 'p')
            ->innerJoin('l.receipt', 'r')
            ->leftJoin('r.store', 's')
            ->leftJoin('l.product', 'p')
            ->andWhere('l.user = :user')
            ->andWhere('r.status = :status')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('status', CourseReceipt::STATUS_CONFIRMED)
            ->orderBy('r.purchaseDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Lignes des tickets confirmes qui portent un de ces produits.
     *
     * @param CourseProduct[] $products
     * @return CourseReceiptLine[]
     */
    public function findConfirmedForProducts(User $user, array $products): array
    {
        if ($products === []) {
            return [];
        }

        return $this->createQueryBuilder('l')
            ->select('l', 'r')
            ->innerJoin('l.receipt', 'r')
            ->andWhere('l.user = :user')
            ->andWhere('l.product IN (:products)')
            ->andWhere('r.status = :status')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('products', $products)
            ->setParameter('status', CourseReceipt::STATUS_CONFIRMED)
            ->getQuery()
            ->getResult();
    }

    /**
     * Tickets des lignes de findConfirmedForProducts().
     *
     * @param CourseProduct[] $products
     *
     * @return list<int> identifiants
     */
    public function confirmedReceiptIdsForProducts(User $user, array $products): array
    {
        $products = array_filter($products, static fn (CourseProduct $product): bool => $product->getId() !== null);
        if ($products === []) {
            return [];
        }

        return array_map(intval(...), $this->createQueryBuilder('l')
            ->select('DISTINCT r.id')
            ->innerJoin('l.receipt', 'r')
            ->andWhere('l.user = :user')
            ->andWhere('l.product IN (:products)')
            ->andWhere('r.status = :status')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('products', $products)
            ->setParameter('status', CourseReceipt::STATUS_CONFIRMED)
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * Nombre de lignes de ticket de chaque produit, tous tickets confondus (en attente, confirmes, archives): un
     * produit qui en a une seule est archive par « Supprimer », jamais efface.
     *
     * @return array<int, int> par identifiant de produit
     */
    public function countAllByProduct(User $user): array
    {
        $rows = $this->createQueryBuilder('l')
            ->select('IDENTITY(l.product) AS product', 'COUNT(l.id) AS n')
            ->andWhere('l.user = :user')
            ->andWhere('l.product IS NOT NULL')
            ->setParameter('user', $user)
            ->groupBy('l.product')
            ->getQuery()
            ->getArrayResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['product']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * Date du dernier achat de chaque produit, d'apres les tickets confirmes non archives.
     *
     * @return array<int, \DateTimeImmutable> par identifiant de produit
     */
    public function lastPurchaseByProduct(User $user): array
    {
        $rows = $this->createQueryBuilder('l')
            ->select('IDENTITY(l.product) AS product', 'MAX(r.purchaseDate) AS last')
            ->innerJoin('l.receipt', 'r')
            ->andWhere('l.user = :user')
            ->andWhere('l.product IS NOT NULL')
            ->andWhere('r.status = :status')
            ->andWhere('r.archivedAt IS NULL')
            ->andWhere('r.purchaseDate IS NOT NULL')
            ->setParameter('user', $user)
            ->setParameter('status', CourseReceipt::STATUS_CONFIRMED)
            ->groupBy('l.product')
            ->getQuery()
            ->getArrayResult();
        $dates = [];
        foreach ($rows as $row) {
            if ($row['last'] !== null) {
                $dates[(int) $row['product']] = new \DateTimeImmutable((string) $row['last']);
            }
        }

        return $dates;
    }

    /**
     * Nombre d'achats confirmes de chaque produit.
     *
     * @return array<int, int> nombre de lignes par identifiant de produit
     */
    public function countConfirmedByProduct(User $user): array
    {
        $rows = $this->createQueryBuilder('l')
            ->select('IDENTITY(l.product) AS product', 'COUNT(l.id) AS purchases')
            ->innerJoin('l.receipt', 'r')
            ->andWhere('l.user = :user')
            ->andWhere('l.product IS NOT NULL')
            ->andWhere('r.status = :status')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('status', CourseReceipt::STATUS_CONFIRMED)
            ->groupBy('l.product')
            ->getQuery()
            ->getArrayResult();

        return array_column(array_map(static fn (array $row): array => ['product' => (int) $row['product'], 'purchases' => (int) $row['purchases']], $rows), 'purchases', 'product');
    }

    /**
     * Codes-barres lus sur les tickets confirmes de chaque produit (ou saisis a la relecture d'un ticket).
     *
     * @return array<int, array<string, true>> codes-barres par identifiant de produit
     */
    public function barcodesReadByProduct(User $user): array
    {
        $rows = $this->createQueryBuilder('l')
            ->select('IDENTITY(l.product) AS product', 'l.barcode AS barcode')
            ->distinct()
            ->innerJoin('l.receipt', 'r')
            ->andWhere('l.user = :user')
            ->andWhere('l.product IS NOT NULL')
            ->andWhere('l.barcode IS NOT NULL')
            ->andWhere('r.status = :status')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('status', CourseReceipt::STATUS_CONFIRMED)
            ->getQuery()
            ->getArrayResult();
        $read = [];
        foreach ($rows as $row) {
            if ((string) $row['barcode'] !== '') {
                $read[(int) $row['product']][(string) $row['barcode']] = true;
            }
        }

        return $read;
    }

    /**
     * Produits dont un ticket confirme porte ce code-barres.
     *
     * @param string $key empreinte du code (CourseTextKey::ofBarcode())
     *
     * @return int[] identifiants de produit
     */
    public function productsReadWithBarcode(User $user, string $key): array
    {
        return array_map('intval', $this->createQueryBuilder('l')
            ->select('IDENTITY(l.product) AS product')
            ->distinct()
            ->innerJoin('l.receipt', 'r')
            ->andWhere('l.user = :user')
            ->andWhere('l.textKey = :key')
            ->andWhere('l.product IS NOT NULL')
            ->andWhere('r.status = :status')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('key', $key)
            ->setParameter('status', CourseReceipt::STATUS_CONFIRMED)
            ->getQuery()
            ->getSingleColumnResult());
    }

    /** @return CourseReceiptLine[] */
    public function findConfirmedForProduct(User $user, CourseProduct $product): array
    {
        return $this->createQueryBuilder('l')
            ->select('l', 'r', 's')
            ->innerJoin('l.receipt', 'r')
            ->leftJoin('r.store', 's')
            ->andWhere('l.user = :user')
            ->andWhere('l.product = :product')
            ->andWhere('r.status = :status')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('product', $product)
            ->setParameter('status', CourseReceipt::STATUS_CONFIRMED)
            ->orderBy('r.purchaseDate', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
