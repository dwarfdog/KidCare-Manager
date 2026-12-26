<?php

namespace App\Repository;

use App\Entity\CourseOffer;
use App\Entity\CourseProduct;
use App\Entity\User;
use App\Service\Course\CoursePriceBook;
use App\Service\Course\CourseUnits;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseOffer> */
class CourseOfferRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseOffer::class);
    }

    /**
     * L'offre deja enregistree, la meme que celle-ci (identity()). Une offre retiree ne compte pas.
     */
    public function findSame(CourseOffer $offer): ?CourseOffer
    {
        foreach ($this->findBy(['user' => $offer->getUser(), 'product' => $offer->getProduct(), 'store' => $offer->getStore(), 'archivedAt' => null]) as $known) {
            if (self::identity($known) === self::identity($offer)) {
                return $known;
            }
        }

        return null;
    }

    /**
     * Ce qui distingue deux offres: article, magasin, prix (avec son unite et son contenu), dates et note. La seule
     * regle « meme offre » de l'application. Le contenu se compare converti, et celui de l'article vaut pour une offre
     * qui n'en porte pas: sur un article de 500 g, « 0,5 kg », « 500 g » et aucun contenu disent la meme chose.
     */
    public static function identity(CourseOffer $offer): string
    {
        $product = $offer->getProduct();
        $content = $offer->getContent() ?? ($product !== null ? CoursePriceBook::productContent($product) : null);
        $family = $content !== null ? CourseUnits::family($content['unit']) : null;
        $count = $offer->getUnitCount() ?? $product?->getUnitCount() ?? 1.0;

        return implode('|', [
            (int) $product?->getId(),
            (int) $offer->getStore()?->getId(),
            number_format($offer->getUnitPrice(), 4, '.', ''),
            $offer->getUnit(),
            $family === null ? '' : $family . ':' . number_format((float) CourseUnits::convert($content['quantity'], $content['unit'], $family === 'mass' ? CourseProduct::UNIT_G : CourseProduct::UNIT_ML), 3, '.', ''),
            number_format($count, 3, '.', ''),
            $offer->getStartsOn()->format('Y-m-d'),
            $offer->getEndsOn()->format('Y-m-d'),
            trim((string) $offer->getNote()),
        ]);
    }

    /** @return CourseOffer[] offres non archivees, les plus recentes d'abord */
    public function findForUser(User $user): array
    {
        return $this->createQueryBuilder('o')
            ->andWhere('o.user = :user')
            ->andWhere('o.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->orderBy('o.endsOn', 'DESC')
            ->addOrderBy('o.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /** @return CourseOffer[] offres valables ce jour-la */
    public function findActiveOn(User $user, \DateTimeInterface $day): array
    {
        return $this->createQueryBuilder('o')
            ->andWhere('o.user = :user')
            ->andWhere('o.archivedAt IS NULL')
            ->andWhere('o.startsOn <= :day')
            ->andWhere('o.endsOn >= :day')
            ->setParameter('user', $user)
            ->setParameter('day', $day->format('Y-m-d'))
            ->getQuery()
            ->getResult();
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?CourseOffer
    {
        return $this->findOneBy(['user' => $user, 'publicId' => $publicId]);
    }
}
