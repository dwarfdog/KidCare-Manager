<?php

namespace App\Service\Course;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\User;
use App\Repository\CourseProductRepository;
use App\Service\BankEncryptionService;
use App\Service\FrenchNumber;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Ce qu'une ligne de ticket devient une fois rattachee a un article, dit en clair avant la confirmation:
 *  - a quoi elle est rattachee: le type de produit et l'article (« Marque · précision · contenu »);
 *  - le suivi de prix qu'elle nourrit, calcule avec le prix et le contenu de cette ligne (« Suivi du prix de :
 *    Saint-Yorre · pack · 6 × 1,15 l — 0,47 € / l »): la meme regle que le releve des prix
 *    (App\Service\Course\CoursePriceBook::measure(), puis l'unite de comparaison du type);
 *  - bouteille ou pack: quand l'article a des freres dans son type (meme marque, autre contenu), le prix de
 *    la ligne est compare au dernier prix de chacun. S'il est loin de celui de l'article choisi et proche
 *    de celui d'un frere, c'est dit, avec de quoi changer d'un clic. Rien n'est jamais change d'office.
 */
final class CourseLineInsight implements ResetInterface
{
    /**
     * Un prix « correspond » a un dernier prix quand il n'en differe pas de plus d'un quart (dans un sens ou dans
     * l'autre).
     */
    public const TOLERANCE = 1.25;

    /** @var array<int, array<int, list<CourseProduct>>> articles en service de chaque type, par compte */
    private array $members = [];

    public function __construct(
        private readonly CoursePriceBook $book,
        private readonly CourseArticles $articles,
        private readonly CourseProductRepository $products,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    /**
     * L'ouvrier de la file garde les services d'un travail a l'autre, mais pas les entites: rien de lu avant ne sert
     * apres.
     */
    public function reset(): void
    {
        $this->members = [];
    }

    /**
     * @param string     $label       libelle de la ligne sur le ticket
     * @param float|null $unitPrice   prix normal a l'unite de la ligne (null: pas encore de prix)
     * @param float|null $typed       contenu saisi sur la ligne (poids, volume ou nombre de pieces de cet achat)
     * @param string|null $typedUnit  g, kg, ml, l ou piece
     * @param float|null $keptCount   nombre d'unites garde sur la ligne a la reunion de deux articles
     * @param float|null $kept        poids ou volume garde de meme
     * @param string|null $keptUnit   g, kg, ml ou l
     *
     * @return array{type: ?string, article: string, ticketName: string, tracking: string, price: ?string, pack: ?array{text: string, id: string, type: ?string, article: string}}
     */
    public function describe(User $user, CourseProduct $product, string $label, string $unit, ?float $unitPrice, ?float $typed = null, ?string $typedUnit = null, ?float $keptCount = null, ?float $kept = null, ?string $keptUnit = null): array
    {
        $group = self::typeOf($product);
        $article = $this->articles->label($product);
        $price = null;
        $tracking = 'Suivi du prix de : ' . $article;
        if ($unitPrice !== null && $unitPrice > 0) {
            [$written, $note, $brought] = $this->comparePrice($product, $group, $label, $unit, $unitPrice, $typed, $typedUnit, $keptCount, $kept !== null && $kept > 0 && in_array($keptUnit, CourseProduct::CONTENT_UNITS, true) ? ['quantity' => $kept, 'unit' => (string) $keptUnit] : null);
            $price = $brought ? $written : null;
            $tracking .= ' — ' . $written . $note;
        }

        return [
            'type' => $group !== null ? (string) $this->encryption->decrypt($group->getEncryptedName()) : null,
            'article' => $article,
            'ticketName' => $this->articles->name($product),
            'tracking' => $tracking,
            'price' => $price,
            'pack' => $unitPrice !== null && $unitPrice > 0 ? $this->pack($user, $product, $group, $unit, $unitPrice) : null,
        ];
    }

    /**
     * Le prix de la ligne dans l'unite de comparaison du type, et ce qu'il faut en dire. Un prix qui n'y est pas ramene
     * dit ce que l'on a pour ce prix: « 2,60 € les 3 pièces », « 1,50 € les 500 g ».
     *
     * @param array{quantity: float, unit: string}|null $keptContent poids ou volume garde a la reunion de deux articles
     *
     * @return array{0: string, 1: string, 2: bool} le prix ecrit, la remarque, et vrai quand ce prix est dans l'unite de comparaison
     */
    private function comparePrice(CourseProduct $product, ?CourseProductGroup $group, string $label, string $unit, float $unitPrice, ?float $typed, ?string $typedUnit, ?float $keptCount, ?array $keptContent): array
    {
        $typedContent = $typed !== null && $typed > 0 && in_array($typedUnit, CourseProduct::CONTENT_UNITS, true) ? ['quantity' => $typed, 'unit' => (string) $typedUnit] : null;
        $own = CoursePriceBook::productContent($product);
        $measure = CoursePriceBook::measure($label, $unit, $unitPrice, $own, $typedContent ?? $keptContent);
        // Nombre d'unites de cet achat: saisi ou garde sur la ligne, sinon lu dans le libelle, sinon celui de
        // l'article.
        $typedCount = $typed !== null && $typed > 0 && $typedUnit === CourseProduct::UNIT_PIECE ? $typed : null;
        $count = $typedCount ?? $keptCount ?? $measure['count'] ?? $product->getUnitCount();
        $compareUnit = $group !== null ? $group->getCompareUnit() : $product->getCompareUnit();
        $compareUnit = $compareUnit === CourseProduct::UNIT_PIECE ? CourseProductGroup::COMPARE_UNIT : $compareUnit;
        $compareLabel = $group !== null ? $group->getCompareLabel() : $product->getCompareLabel();
        $compare = CourseUnits::compare($unitPrice, $unit, $measure['content'], $count, $compareUnit, $compareLabel);
        $bought = $unit === CourseProduct::UNIT_PIECE ? CourseUnits::phrase($count, $measure['content']['quantity'] ?? null, $measure['content']['unit'] ?? null, $compareLabel) : '';
        $sold = $bought !== '' ? CourseUnits::amount($unitPrice, $unit) . ' ' . $bought : CourseUnits::unitPrice($unitPrice, $unit);
        if ($compare === null) {
            $wanted = match ($compareUnit) {
                CourseProduct::UNIT_KG => 'au kilo',
                CourseProduct::UNIT_L => 'au litre',
                default => 'à l\'unité',
            };

            return [$sold, sprintf(' (prix %s non calculable : %s)', $wanted, $compareUnit === CourseProductGroup::COMPARE_UNIT ? 'le nombre d\'unités du paquet n\'est pas connu' : 'le poids ou le volume de l\'article n\'est pas connu, ou n\'est pas de cette unité'), false];
        }
        $note = match (true) {
            $typedContent !== null || $typedCount !== null => ' (avec le contenu noté sur cette ligne)',
            $keptContent !== null => sprintf(' (avec le contenu gardé de la fiche réunie : %s)', CourseUnits::content($keptContent['quantity'], $keptContent['unit'])),
            // Le contenu lu dans le libelle n'est dit que s'il n'est pas deja celui de la fiche de l'article.
            $measure['contentSource'] === 'label' && $measure['content'] !== null && !CourseUnits::sameContent($own, $measure['content']) => sprintf(' (contenu lu dans le libellé : %s)', CourseUnits::content($measure['content']['quantity'], $measure['content']['unit'])),
            default => '',
        };

        return [$compare['unit'] === CourseProduct::UNIT_PIECE ? $sold : CourseUnits::price($compare['price'], $compare['label']), $note, true];
    }

    /**
     * @return array{text: string, id: string, type: ?string, article: string}|null
     */
    private function pack(User $user, CourseProduct $product, ?CourseProductGroup $group, string $unit, float $unitPrice): ?array
    {
        if ($group === null || $product->getId() === null) {
            return null;
        }
        $brand = CourseProductOrganizer::key((string) $this->articles->brand($product));
        $pack = $this->articles->pack($product);
        $siblings = [];
        foreach ($this->membersOf($user, $group) as $other) {
            // Un frere: meme type, meme marque, autre contenu.
            if ($other !== $product && $brand !== '' && CourseProductOrganizer::key((string) $this->articles->brand($other)) === $brand && $this->articles->pack($other) !== $pack) {
                $siblings[(int) $other->getId()] = $other;
            }
        }
        if ($siblings === []) {
            return null;
        }
        $latest = $this->book->latest($user, [$product, ...array_values($siblings)])['products'];
        $chosenLast = self::lastPrice($latest[(int) $product->getId()] ?? [], $unit, $product);
        $candidates = [];
        foreach ($siblings as $id => $other) {
            $last = self::lastPrice($latest[$id] ?? [], $unit, $other);
            if ($last !== null) {
                $candidates[] = ['key' => (string) $id, 'last' => $last];
            }
        }
        $better = self::plausibleSibling($unitPrice, $chosenLast, $candidates);
        if ($better === null || $chosenLast === null) {
            return null;
        }
        $sibling = $siblings[(int) $better];
        $siblingLast = array_values(array_filter($candidates, static fn (array $one): bool => $one['key'] === $better))[0]['last'];
        $euros = static fn (float $amount): string => FrenchNumber::money($amount);

        return [
            'text' => sprintf('%s : ce prix correspond plutôt à « %s » (dernier prix %s) qu\'à « %s » (%s).', $euros($unitPrice), $this->articles->label($sibling), $euros($siblingLast), $this->articles->label($product), $euros($chosenLast)),
            'id' => $sibling->getPublicId(),
            'type' => (string) $this->encryption->decrypt($group->getEncryptedName()),
            'article' => $this->articles->label($sibling),
        ];
    }

    /**
     * Distingue la bouteille du pack: rend la cle du frere dont le dernier prix correspond au prix de la ligne, quand
     * celui de l'article choisi n'y correspond pas. Null: rien a signaler (le prix correspond a l'article
     * choisi, son dernier prix n'est pas connu, ou aucun frere ne s'en approche).
     *
     * @param list<array{key: string, last: float}> $siblings dernier prix de chaque frere
     */
    public static function plausibleSibling(float $price, ?float $chosenLast, array $siblings, float $tolerance = self::TOLERANCE): ?string
    {
        if ($price <= 0 || $chosenLast === null || $chosenLast <= 0) {
            return null;
        }
        $gap = static fn (float $last): float => abs(log($price / $last));
        if ($gap($chosenLast) <= log($tolerance)) {
            return null;
        }
        $best = null;
        foreach ($siblings as $sibling) {
            if ($sibling['last'] > 0 && $gap($sibling['last']) <= log($tolerance) && ($best === null || $gap($sibling['last']) < $gap($best['last']))) {
                $best = $sibling;
            }
        }

        return $best['key'] ?? null;
    }

    /**
     * Dernier prix normal connu du paquet de cet article, tous magasins confondus, dans cette unite de vente (hors
     * offre saisie). Le prix d'un paquet d'un autre contenu n'en dit rien: il est passe.
     *
     * @param array<int, array<string, mixed>> $byStore
     */
    private static function lastPrice(array $byStore, string $unit, CourseProduct $product): ?float
    {
        $last = null;
        $pack = CoursePackPrices::known(['unit' => CourseProduct::UNIT_PIECE, 'content' => CoursePriceBook::productContent($product), 'count' => $product->getUnitCount()], $product);
        foreach ($byStore as $price) {
            $price = CoursePackPrices::known($price, $product);
            if ($price['source'] === CoursePriceObservation::SOURCE_OFFER || ($price['discounted'] ?? false) || $price['unit'] !== $unit || $price['unitPrice'] <= 0 || CoursePackPrices::differ($pack, $price)) {
                continue;
            }
            if ($last === null || $price['date'] > $last['date']) {
                $last = $price;
            }
        }

        return $last !== null ? (float) $last['unitPrice'] : null;
    }

    private static function typeOf(CourseProduct $product): ?CourseProductGroup
    {
        $group = $product->getGroup();

        return $group !== null && !$group->isArchived() ? $group : null;
    }

    /** @return list<CourseProduct> */
    private function membersOf(User $user, CourseProductGroup $group): array
    {
        $userId = (int) $user->getId();
        if (!isset($this->members[$userId])) {
            // Tous les articles en service, lus une fois pour toutes les lignes du ticket.
            $this->members[$userId] = [];
            foreach ($this->products->findActiveForUser($user) as $product) {
                if ($product->getGroup() !== null) {
                    $this->members[$userId][(int) $product->getGroup()->getId()][] = $product;
                }
            }
        }

        return $this->members[$userId][(int) $group->getId()] ?? [];
    }
}
