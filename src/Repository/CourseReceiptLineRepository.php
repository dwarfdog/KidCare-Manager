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
