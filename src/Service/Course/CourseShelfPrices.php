<?php

namespace App\Service\Course;

use App\Entity\CourseOffer;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CourseOfferRepository;
use App\Repository\CoursePriceObservationRepository;
use App\Repository\CourseStoreRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Prix vu en rayon, saisi par l'utilisateur: il compte comme le prix d'un ticket (prix normal, date du jour, magasin
 * choisi) dans les comparaisons, les parcours et les alertes, sans etre un achat: rien dans les depenses, rien dans la
 * Banque.
 *
 * Le meme jour, dans le meme magasin, le ticket passe devant. Case « C'est une promotion » cochee, il devient une offre
 * (CourseOffer) valable jusqu'a la date donnee.
 */
final class CourseShelfPrices
{
    /** Duree proposee d'une promotion vue en rayon, quand l'ecran ne donne pas de date de fin. */
    public const PROMO_DAYS = 7;
    public const NOTE = 'Vu en rayon';
    /** Dit a l'ecran quand une offre strictement identique existe deja (addOffer()). */
    public const ALREADY = 'Cette offre est déjà enregistrée (même article, même magasin, même prix, mêmes dates, même note) : rien n\'a été ajouté.';
    /** Au-dela, un prix saisi est une faute de frappe. */
    public const MAX_PRICE = 9999.0;
    private const LISTED = 20;

    public function __construct(
        private readonly CoursePriceObservationRepository $observations,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseStoreRepository $stores,
        private readonly CourseOfferRepository $offers,
    ) {
    }

    /**
     * Enregistre une offre, d'ou qu'elle vienne (page « Offres », promotion vue en rayon, etiquette, rejeu sans
     * reseau).
     *
     * Strictement la meme qu'une offre deja la: rien n'est ajoute.
     *
     * @return bool faux quand elle existait deja
     */
    public function addOffer(CourseOffer $offer): bool
    {
        if ($this->offers->findSame($offer) !== null) {
            return false;
        }
        $this->entityManager->persist($offer);
        $this->entityManager->flush();
        if ($offer->getProduct() !== null) {
            $this->followFirstPrice($offer->getProduct());
        }

        return true;
    }

    /**
     * Un prix vu en rayon tel qu'il est saisi (fenetre de la liste, fiche, lecteur de code-barres, ou rejeu d'une
     * saisie faite sans reseau): store (identifiant public du magasin), price, unit, promo, until (AAAA-MM-JJ).
     *
     * Facultatif, « Pour ce prix seulement »: contentCount, contentEach, contentUnit, le contenu du paquet vu quand il
     * differe de celui de l'article (qui n'est pas touche).
     * Les memes regles partout; « error » dit ce qui manque, et rien n'est alors enregistre.
     *
     * @param array<string, mixed>    $data
     * @param \DateTimeImmutable|null $on   jour ou le prix a ete vu (saisie faite sans reseau); sinon aujourd'hui
     * @param array{quantity: ?float, unit: ?string, count: ?float, sold: string}|null $own prix note pour un article
     *     reuni a celui-ci: ce qu'il en garde (CourseProductManager::ownContent())
     *
     * @return array{error: ?string, kind: ?string, until: ?\DateTimeImmutable, known: bool} known: promotion deja enregistree, rien n'a ete ajoute
     */
    public function submit(User $user, CourseProduct $product, array $data, ?\DateTimeImmutable $on = null, ?array $own = null): array
    {
        $fail = static fn (string $error): array => ['error' => $error, 'kind' => null, 'until' => null, 'known' => false];
        $day = ($on ?? new \DateTimeImmutable())->setTime(0, 0);
        $store = is_string($data['store'] ?? null) ? $this->stores->findOneForUserByPublicId($user, $data['store']) : null;
        if ($store === null || $store->isArchived()) {
            return $fail('Choisissez le magasin où vous avez vu ce prix.');
        }
        $price = self::price($data['price'] ?? null);
        if ($price === null) {
            return $fail('Indiquez le prix vu en rayon (un nombre, par exemple 1,89).');
        }
        $unit = in_array($data['unit'] ?? null, CourseProduct::UNITS, true) ? (string) $data['unit'] : ($own['sold'] ?? self::usualUnit($product));
        $promo = filter_var($data['promo'] ?? false, FILTER_VALIDATE_BOOL);
        $until = null;
        if ($promo && is_string($data['until'] ?? null) && $data['until'] !== '') {
            $until = CourseDates::day($data['until']);
            if ($until === null || $until < $day) {
                return $fail($on === null ? 'La fin de la promotion doit être une date, aujourd\'hui ou plus tard.' : 'La fin de la promotion doit être une date, le jour où le prix a été vu ou plus tard.');
            }
        }

        $content = self::contentOf($data, $unit, $own);
        if ($content === false) {
            return $fail('Le contenu donné pour ce prix n\'a pas été compris (par exemple 2 × 100 g).');
        }

        return ['error' => null] + $this->record($user, $product, $store, $price, $unit, $promo, $until, $on, $content, $own !== null);
    }

    /**
     * Le contenu propre a un prix: celui de la saisie, sinon ce qu'il garde d'un article reuni; null: celui de la
     * fiche; faux: saisie incomprise.
     *
     * @param array<string, mixed> $data
     * @param array{quantity: ?float, unit: ?string, count: ?float, sold: string}|null $own
     *
     * @return array{quantity: ?float, unit: ?string, count: ?float}|false|null
     */
    private static function contentOf(array $data, string $unit, ?array $own): array|false|null
    {
        if ($unit !== CourseProduct::UNIT_PIECE) {
            return null;
        }
        if (is_scalar($data['contentEach'] ?? null) && trim((string) $data['contentEach']) !== '') {
            return self::content($data) ?? false;
        }

        return $own !== null && ($own['quantity'] !== null || $own['count'] !== null) ? ['quantity' => $own['quantity'], 'unit' => $own['unit'], 'count' => $own['count']] : null;
    }

    /**
     * Vrai si ce prix deja note vaut pour le meme contenu et le meme nombre d'unites que $content.
     *
     * @param array{quantity: ?float, unit: ?string, count: ?float}|null $content null: ceux de la fiche
     */
    private static function samePack(CoursePriceObservation $price, CourseProduct $product, ?array $content): bool
    {
        $card = CoursePriceBook::productContent($product);
        $own = isset($content['quantity'], $content['unit']) ? ['quantity' => $content['quantity'], 'unit' => $content['unit']] : $card;

        return CourseUnits::sameContent($price->getContent() ?? $card, $own)
            && CourseUnits::sameCount($price->getUnitCount() ?? $product->getUnitCount(), $content['count'] ?? $product->getUnitCount());
    }

    /**
     * Unite de vente d'un prix saisi sans unite: un paquet dont le contenu est connu a un prix a la piece, meme si
     * l'article est dit « vendu au kilo ».
     */
    public static function usualUnit(CourseProduct $product): string
    {
        return CoursePriceBook::productContent($product) !== null || $product->getUnitCount() !== null ? CourseProduct::UNIT_PIECE : $product->getDefaultUnit();
    }

    /**
     * Un prix ecrit a la main (« 1,89 », « 1 234,50 € »), ou null s'il n'est pas un nombre entre 0,01 et MAX_PRICE: la
     * meme regle pour un prix vu en rayon et pour une offre.
     */
    public static function price(mixed $value): ?float
    {
        $price = is_scalar($value) ? CourseNumbers::tryParse((string) $value) : null;
        $price = $price !== null && is_finite($price) ? round($price, 2) : 0.0;

        return $price > 0 && $price <= self::MAX_PRICE ? $price : null;
    }

    /**
     * Contenu saisi pour un prix: nombre d'unites (1 par defaut) × contenu d'une unite.
     *
     * @param array<string, mixed> $data
     *
     * @return array{quantity: float, unit: string, count: float}|null
     */
    public static function content(array $data): ?array
    {
        $number = static fn (mixed $value): float => is_scalar($value) ? (CourseNumbers::tryParse((string) $value) ?? 0.0) : 0.0;
        $count = trim(is_scalar($data['contentCount'] ?? null) ? (string) $data['contentCount'] : '') === '' ? 1.0 : $number($data['contentCount']);
        $each = $number($data['contentEach'] ?? null);
        $unit = $data['contentUnit'] ?? null;
        if (round($count, 3) <= 0 || $count > 999 || round($each, 3) <= 0 || round($count * $each, 3) <= 0 || $each > 99999 || !in_array($unit, CourseProduct::CONTENT_UNITS, true)) {
            return null;
        }

        return ['quantity' => round($count * $each, 3), 'unit' => (string) $unit, 'count' => $count];
    }

    /**
     * @param array{quantity: ?float, unit: ?string, count: ?float}|null $content contenu propre a ce prix
     * @param bool $merged vrai: prix note pour un article reuni a celui-ci (recordMany(), « merged »)
     *
     * @return array{kind: 'shelf'|'offer', until: ?\DateTimeImmutable, known: bool}
     */
    public function record(User $user, CourseProduct $product, CourseStore $store, float $price, string $unit, bool $promo, ?\DateTimeImmutable $until = null, ?\DateTimeImmutable $on = null, ?array $content = null, bool $merged = false): array
    {
        // $on: le jour ou le prix a ete vu, quand il a ete note sans reseau et envoye plus tard.
        $today = $on !== null ? $on->setTime(0, 0) : new \DateTimeImmutable('today');
        if ($promo) {
            $until = $until !== null && $until >= $today ? $until : $today->modify('+' . self::PROMO_DAYS . ' days');
            $offer = (new CourseOffer())
                ->setUser($user)
                ->setProduct($product)
                ->setStore($store)
                ->setUnitPrice($price)
                ->setUnit($unit)
                ->setContent($content['quantity'] ?? null, $content['unit'] ?? null, $content['count'] ?? null)
                ->setStartsOn(\DateTime::createFromImmutable($today))
                ->setEndsOn(\DateTime::createFromImmutable($until))
                ->setNote(self::NOTE);
            if ($content !== null && $content['quantity'] === null) {
                $offer->setUnitCount($content['count']);
            }

            return ['kind' => 'offer', 'until' => $until, 'known' => !$this->addOffer($offer)];
        }
        $this->recordMany($user, [['product' => $product, 'store' => $store, 'price' => $price, 'unit' => $unit, 'on' => $today] + ($on !== null ? ['at' => $on] : []) + ($content !== null ? ['content' => $content] : []) + ($merged ? ['merged' => true] : [])]);

        return ['kind' => 'shelf', 'until' => null, 'known' => false];
    }

    /**
     * Enregistre des prix vus en rayon, chacun a sa date.
     *
     * Un seul par article, magasin et jour: une nouvelle saisie corrige la precedente.
     *
     * « merged »: prix note pour un article reuni a celui-ci; il ne corrige qu'un prix du meme contenu, et les autres
     * restent, comme dans dropRepeats().
     *
     * « at »: l'heure ou le prix a ete vu, quand il arrive plus tard (note sans reseau); sinon l'heure de
     * l'enregistrement.
     *
     * @param list<array{product: CourseProduct, store: CourseStore, price: float, unit: string, on: \DateTimeImmutable, at?: \DateTimeImmutable, merged?: bool, content?: array{quantity: ?float, unit: ?string, count: ?float}}> $prices
     */
    public function recordMany(User $user, array $prices): void
    {
        foreach ($prices as $one) {
            $on = \DateTime::createFromImmutable($one['on']->setTime(0, 0));
            foreach ($this->observations->findBy(['user' => $user, 'product' => $one['product'], 'store' => $one['store'], 'source' => CoursePriceObservation::SOURCE_SHELF, 'observedOn' => $on]) as $same) {
                if (!isset($one['merged']) || self::samePack($same, $one['product'], $one['content'] ?? null)) {
                    $this->entityManager->remove($same);
                }
            }
            $observation = (new CoursePriceObservation())
                ->setUser($user)
                ->setProduct($one['product'])
                ->setStore($one['store'])
                ->setSource(CoursePriceObservation::SOURCE_SHELF)
                ->setObservedOn($on)
                ->setUnit($one['unit'])
                ->setUnitPrice($one['price']);
            if (isset($one['content'])) {
                $observation->setContent($one['content']['quantity'], $one['content']['unit'])->setUnitCount($one['content']['count']);
            }
            if (isset($one['at'])) {
                $observation->setRecordedAt($one['at']);
            }
            $this->entityManager->persist($observation);
        }
        $this->entityManager->flush();
        foreach ($prices as $one) {
            $this->followFirstPrice($one['product']);
        }
    }

    /**
     * « Vendu » d'un article jamais achete suit son premier prix saisi (vu en rayon, ou offre): un prix de paquet dit
     * « à la pièce », un prix au kilo ou au litre dit « au poids » ou « au volume » quand aucun contenu de paquet n'est
     * connu.
     *
     * Des qu'il a un second prix ou un achat, rien ne change: le reglage de la fiche reste.
     */
    public function followFirstPrice(CourseProduct $product): void
    {
        $lines = (int) $this->entityManager->createQuery(sprintf('SELECT COUNT(l.id) FROM %s l WHERE l.product = :product', CourseReceiptLine::class))->setParameter('product', $product)->getSingleScalarResult();
        $seen = $this->entityManager->createQuery(sprintf('SELECT o.unit FROM %s o WHERE o.product = :product AND o.source = :shelf', CoursePriceObservation::class))->setParameter('product', $product)->setParameter('shelf', CoursePriceObservation::SOURCE_SHELF)->setMaxResults(2)->getSingleColumnResult();
        $offers = $this->entityManager->createQuery(sprintf('SELECT o.unit FROM %s o WHERE o.product = :product', CourseOffer::class))->setParameter('product', $product)->setMaxResults(2)->getSingleColumnResult();
        $units = [...$seen, ...$offers];
        if ($lines > 0 || count($units) !== 1) {
            return;
        }
        $packed = CoursePriceBook::productContent($product) !== null || $product->getUnitCount() !== null;
        $unit = match (CourseUnits::family((string) $units[0])) {
            'mass' => $packed ? null : CourseProduct::UNIT_KG,
            'volume' => $packed ? null : CourseProduct::UNIT_L,
            default => CourseProduct::UNIT_PIECE,
        };
        if ($unit !== null && $unit !== $product->getDefaultUnit()) {
            $product->setDefaultUnit($unit);
            $this->entityManager->flush();
        }
    }

    /**
     * Apres la reunion de deux articles ou de deux magasins: retire les offres identiques
     * (CourseOfferRepository::identity(), la plus ancienne reste) et les prix vus en rayon en double (meme article,
     * magasin, jour et contenu: le dernier enregistre reste, comme dans recordMany()).
     *
     * Deux prix du meme jour pour des contenus differents restent tous les deux. Ce qui est deja en memoire est relu
     * avant d'etre compare.
     */
    public function dropRepeats(User $user, ?CourseProduct $product, ?CourseStore $store): void
    {
        $where = ['user' => $user] + ($product !== null ? ['product' => $product] : []) + ($store !== null ? ['store' => $store] : []);
        $seen = [];
        foreach ($this->offers->findBy($where + ['archivedAt' => null], ['id' => 'ASC']) as $offer) {
            $this->entityManager->refresh($offer);
            $identity = CourseOfferRepository::identity($offer);
            isset($seen[$identity]) ? $offer->archive() : $seen[$identity] = true;
        }
        $seen = [];
        foreach ($this->observations->findBy($where + ['source' => CoursePriceObservation::SOURCE_SHELF], ['recordedAt' => 'DESC', 'id' => 'DESC']) as $price) {
            $this->entityManager->refresh($price);
            $article = $price->getProduct();
            $content = $price->getContent() ?? ($article !== null ? CoursePriceBook::productContent($article) : null);
            $count = $price->getUnitCount() ?? $article?->getUnitCount();
            $same = false;
            $key = (int) $article?->getId() . '|' . (int) $price->getStore()?->getId() . '|' . $price->getObservedOn()->format('Y-m-d');
            foreach ($article !== null ? $seen[$key] ?? [] : [] as [$known, $knownCount]) {
                $same = $same || (CourseUnits::sameContent($known, $content) && CourseUnits::sameCount($knownCount, $count));
            }
            if ($same) {
                $this->entityManager->remove($price);
            } else {
                $seen[$key][] = [$content, $count];
            }
        }
        $this->entityManager->flush();
    }

    /**
     * Le prix vu en rayon du meme jour, pour cet article dans ce magasin, note apres ce moment (un prix note sans
     * reseau et recu plus tard ne doit pas remplacer celui-la), ou null.
     *
     * @param array{quantity: ?float, unit: ?string, count: ?float, sold: string}|null $own  voir submit(): seul un prix du
     *     meme contenu compte alors
     * @param array<string, mixed>                                                     $data la saisie
     */
    public function notedAfter(User $user, CourseProduct $product, string $storePublicId, \DateTimeImmutable $at, ?array $own = null, array $data = []): ?CoursePriceObservation
    {
        $content = $own !== null ? self::contentOf($data, in_array($data['unit'] ?? null, CourseProduct::UNITS, true) ? (string) $data['unit'] : $own['sold'], $own) : null;
        $store = $this->stores->findOneForUserByPublicId($user, $storePublicId);
        if ($store === null) {
            return null;
        }
        $day = \DateTime::createFromImmutable($at->setTime(0, 0));
        $latest = null;
        foreach ($this->observations->findBy(['user' => $user, 'product' => $product, 'store' => $store, 'source' => CoursePriceObservation::SOURCE_SHELF, 'observedOn' => $day]) as $same) {
            if ($same->getRecordedAt() > $at && ($own === null || self::samePack($same, $product, $content ?: null)) && ($latest === null || $same->getRecordedAt() > $latest->getRecordedAt())) {
                $latest = $same;
            }
        }

        return $latest;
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
