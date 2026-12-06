<?php

namespace App\Service\Course;

use App\Entity\CourseOffer;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CoursePriceObservationRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Prix vu en rayon, saisi par l'utilisateur: il compte comme le prix d'un ticket (prix normal, date du
 * jour, magasin choisi) dans les comparaisons, les parcours et les alertes, sans etre un achat: rien dans
 * les depenses, rien dans la Banque. Le meme jour, dans le meme magasin, le ticket passe devant.
 * Case « C'est une promotion » cochee, il devient une offre (CourseOffer) valable jusqu'a la date donnee.
 */
final class CourseShelfPrices
{
    /** Duree proposee d'une promotion vue en rayon, quand l'ecran ne donne pas de date de fin. */
    public const PROMO_DAYS = 7;
    public const NOTE = 'Vu en rayon';
    private const LISTED = 20;

    public function __construct(
        private readonly CoursePriceObservationRepository $observations,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return array{kind: 'shelf'|'offer', until: ?\DateTimeImmutable}
     */
    public function record(User $user, CourseProduct $product, CourseStore $store, float $price, string $unit, bool $promo, ?\DateTimeImmutable $until = null): array
    {
        $today = new \DateTimeImmutable('today');
        if ($promo) {
            $until = $until !== null && $until >= $today ? $until : $today->modify('+' . self::PROMO_DAYS . ' days');
            $offer = (new CourseOffer())
                ->setUser($user)
                ->setProduct($product)
                ->setStore($store)
                ->setUnitPrice($price)
                ->setUnit($unit)
                ->setStartsOn(\DateTime::createFromImmutable($today))
                ->setEndsOn(\DateTime::createFromImmutable($until))
                ->setNote(self::NOTE);
            $this->entityManager->persist($offer);
            $this->entityManager->flush();

            return ['kind' => 'offer', 'until' => $until];
        }
        // Un seul prix vu en rayon par article, magasin et jour: une nouvelle saisie corrige la precedente.
        foreach ($this->observations->findBy(['user' => $user, 'product' => $product, 'store' => $store, 'source' => CoursePriceObservation::SOURCE_SHELF, 'observedOn' => new \DateTime('today')]) as $same) {
            $this->entityManager->remove($same);
        }
        $observation = (new CoursePriceObservation())
            ->setUser($user)
            ->setProduct($product)
            ->setStore($store)
            ->setSource(CoursePriceObservation::SOURCE_SHELF)
            ->setObservedOn(new \DateTime('today'))
            ->setUnit($unit)
            ->setUnitPrice($price);
        $this->entityManager->persist($observation);
        $this->entityManager->flush();

        return ['kind' => 'shelf', 'until' => null];
    }

    /** Retire un prix vu en rayon (erreur de saisie). Faux s'il n'existe pas pour ce compte. */
    public function remove(User $user, int $id): bool
    {
        $observation = $this->observations->findOneBy(['id' => $id, 'user' => $user, 'source' => CoursePriceObservation::SOURCE_SHELF]);
        if ($observation === null) {
            return false;
        }
        $this->entityManager->remove($observation);
        $this->entityManager->flush();

        return true;
    }

    /**
     * Les derniers prix vus en rayon de ces articles, du plus recent au plus ancien.
     *
     * @param CourseProduct[] $products
     * @return list<CoursePriceObservation>
     */
    public function recent(User $user, array $products): array
    {
        if ($products === []) {
            return [];
        }

        return $this->observations->findBy(['user' => $user, 'product' => $products, 'source' => CoursePriceObservation::SOURCE_SHELF], ['observedOn' => 'DESC', 'id' => 'DESC'], self::LISTED);
    }
}
