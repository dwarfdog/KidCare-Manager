<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Service\FrenchNumber;

/**
 * Unites de la partie Courses: libelles, conversions (kg et g, l et ml) et mise en forme.
 *
 * Une quantite a la piece ne se convertit jamais en poids ou en volume: le prix au kilo d'un produit
 * ne dit rien du prix d'une piece.
 */
final class CourseUnits
{
    /** Nom de l'unite comptee quand le type de produit n'en donne pas: une piece, telle que vendue. */
    public const PIECE_LABEL = 'pièce';

    private const LABELS = [
        CourseProduct::UNIT_PIECE => 'pièce',
        CourseProduct::UNIT_KG => 'kg',
        CourseProduct::UNIT_G => 'g',
        CourseProduct::UNIT_L => 'l',
        CourseProduct::UNIT_ML => 'ml',
    ];

    /** Genre des unites comptees les plus courantes, pour ecrire « la tablette » ou « le rouleau » (definite()). */
    private const FEMININE = ['pièce', 'tablette', 'couche', 'capsule', 'dosette', 'pastille', 'lingette', 'serviette', 'portion', 'tranche', 'part', 'boîte', 'boite', 'bouteille', 'canette', 'barre', 'dose', 'feuille', 'gousse', 'brique', 'briquette', 'barquette', 'cartouche', 'lame', 'pile', 'bougie', 'crêpe', 'galette', 'saucisse', 'brioche', 'gaufre', 'gélule', 'compresse', 'recharge', 'gourde', 'paire', 'plaquette', 'plaque', 'poche', 'boule', 'biscotte', 'tasse', 'paille', 'pizza', 'tomate', 'pomme', 'poire', 'banane', 'bûche', 'bande', 'culotte', 'madeleine', 'mousse', 'crème', 'glace', 'tartelette', 'quiche', 'clémentine', 'mandarine', 'carotte', 'courgette', 'salade', 'botte', 'grappe', 'fraise', 'pochette', 'bobine', 'balle', 'bombe', 'conserve', 'mèche', 'brosse', 'languette', 'tortilla', 'mini-tablette'];
    private const MASCULINE = ['sachet', 'rouleau', 'comprimé', 'yaourt', 'pot', 'paquet', 'biscuit', 'cookie', 'pain', 'bonbon', 'gobelet', 'mouchoir', 'coton', 'coton-tige', 'tampon', 'gant', 'masque', 'sac', 'filtre', 'bâton', 'bâtonnet', 'carré', 'steak', 'burger', 'croissant', 'lavage', 'litre', 'morceau', 'cube', 'stick', 'tube', 'verre', 'berlingot', 'bol', 'pansement', 'change', 'savon', 'crayon', 'stylo', 'cahier', 'beignet', 'muffin', 'nem', 'citron', 'kiwi', 'melon', 'poireau', 'chou', 'cornichon', 'glaçon', 'cachet', 'fromage', 'jambon', 'pavé', 'filet', 'nugget', 'sandwich', 'flacon', 'bidon', 'carton', 'lot', 'panier', 'petit-suisse', 'dessert', 'flan', 'gâteau', 'cône', 'galet', 'bouchon', 'bouillon', 'thé', 'café', 'cintre', 'timbre', 'suppositoire', 'patch', 'protège-slip', 'mug'];

    /** Famille de l'unite et nombre d'unites de base (g ou ml) qu'elle contient. */
    private const FAMILIES = [
        CourseProduct::UNIT_KG => ['mass', 1000.0],
        CourseProduct::UNIT_G => ['mass', 1.0],
        CourseProduct::UNIT_L => ['volume', 1000.0],
        CourseProduct::UNIT_ML => ['volume', 1.0],
    ];

    public static function label(string $unit): string
    {
        return self::LABELS[$unit] ?? $unit;
    }

    /**
     * Le nom de l'unite en toutes lettres, dans une phrase: « litre », « kilo », ou le nom de l'unite comptee
     * (« œuf »).
     */
    public static function word(string $label): string
    {
        return ['l' => 'litre', 'kg' => 'kilo'][$label] ?? $label;
    }

    /** « au litre », « au kilo », « par œuf ». */
    public static function per(string $label): string
    {
        return isset(['l' => true, 'kg' => true][$label]) ? 'au ' . self::word($label) : 'par ' . $label;
    }

    /** Famille d'une unite de contenance: « mass » (g, kg), « volume » (ml, l), ou null. */
    public static function family(string $unit): ?string
    {
        return self::FAMILIES[$unit][0] ?? null;
    }

    /** Quantite exprimee dans une autre unite, ou null si les deux unites ne se comparent pas. */
    public static function convert(float $quantity, string $from, string $to): ?float
    {
        if ($from === $to) {
            return $quantity;
        }
        $source = self::FAMILIES[$from] ?? null;
        $target = self::FAMILIES[$to] ?? null;
        if ($source === null || $target === null || $source[0] !== $target[0]) {
            return null;
        }

        return $quantity * $source[1] / $target[1];
    }

    /**
     * Vrai pour deux contenus egaux une fois convertis (« 500 g » et « 0,5 kg »), ou pour deux contenus inconnus.
     *
     * @param array{quantity: float, unit: string}|null $a
     * @param array{quantity: float, unit: string}|null $b
     */
    public static function sameContent(?array $a, ?array $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }
        $converted = self::convert($b['quantity'], $b['unit'], $a['unit']);

        // L'ecart se mesure en grammes ou en millilitres.
        return $converted !== null && abs($converted - $a['quantity']) * (self::FAMILIES[$a['unit']][1] ?? 1.0) < 0.0005;
    }

    /**
     * Pourquoi un prix dont le contenu est connu ne se ramene pas a l'unite de comparaison: poids contre volume.
     *
     * Null quand la raison est ailleurs (contenu inconnu) ou que rien ne s'y oppose.
     *
     * @param array{quantity: float, unit: string}|null $content
     */
    public static function mismatch(?array $content, string $soldUnit, ?string $compareUnit): ?string
    {
        $sold = self::family($soldUnit);
        $family = $sold ?? ($content !== null ? self::family($content['unit']) : null);
        $wanted = $compareUnit !== null ? self::family($compareUnit) : null;
        if ($family === null || $wanted === null || $family === $wanted) {
            return null;
        }

        return ($sold !== null ? 'vendu ' . ($family === 'mass' ? 'au poids' : 'au volume') : 'contenu en ' . ($family === 'mass' ? 'poids' : 'volume')) . ', comparaison ' . ($wanted === 'mass' ? 'au kilo' : 'au litre');
    }

    /**
     * Montant estime d'une liste de courses, au centime: un demi-centime compte pour un centime entier (0,665 € donne
     * 0,67 €), les restes de calcul en virgule flottante mis a part (douze chiffres significatifs).
     *
     * Meme calcul que cents() dans assets/alpine/shop/plan.js: l'appareil et le serveur donnent le meme montant.
     */
    public static function cents(float $value): float
    {
        return floor((float) sprintf('%.11e', $value * 100) + 0.5) / 100;
    }

    /** "3" pour trois pieces, "0,596 kg" pour un poids. */
    public static function quantity(float|string|null $quantity, string $unit): string
    {
        $number = self::trimmed((float) $quantity, 3);

        return $unit === CourseProduct::UNIT_PIECE ? $number : $number . ' ' . self::label($unit);
    }

    /**
     * Un prix sans son unite: deux decimales; sous dix centimes, quand il n'est pas un centime rond, trois, et quatre
     * au gramme ou au millilitre. Meme regle dans le navigateur (priceDecimals(), assets/lib/price_axis.js): les deux
     * sont compares a tests/Fixtures/unit_prices.json.
     *
     * @param string $unit unite de vente, ou nom de l'unite comptee
     */
    public static function amount(float|string|null $price, string $unit): string
    {
        $price = (float) $price;
        $tiny = abs($price) < 0.1 && abs(round($price, 2) - $price) >= 0.00005;

        return FrenchNumber::money($price, $tiny ? (in_array($unit, [CourseProduct::UNIT_G, CourseProduct::UNIT_ML], true) ? 4 : 3) : 2);
    }

    /** Un prix tel que vendu: « 2,00 € » a la piece, « 12,95 € / kg » au poids ou au volume. */
    public static function sold(float|string|null $price, string $unit): string
    {
        return self::amount($price, $unit) . ($unit !== CourseProduct::UNIT_PIECE ? ' / ' . self::label($unit) : '');
    }

    /** "12,95 € / kg", "0,98 € / pièce". */
    public static function unitPrice(float|string|null $price, string $unit): string
    {
        return self::price($price, self::label($unit));
    }

    /**
     * Prix ramene au kilo ou au litre.
     *
     * Pour un produit vendu au poids ou au volume, c'est son prix a l'unite converti; pour un produit vendu a la piece,
     * il faut connaitre sa contenance.
     *
     * @param array{quantity: float, unit: string}|null $content contenance d'une piece
     * @return array{price: float, unit: string}|null null quand le prix ne peut pas etre ramene au kilo ou au litre
     */
    public static function reference(float $unitPrice, string $unit, ?array $content): ?array
    {
        $family = self::FAMILIES[$unit] ?? null;
        if ($family !== null) {
            // 1 kg = 1000 g: un prix au gramme vaut mille fois plus au kilo.
            return ['price' => round($unitPrice * 1000.0 / $family[1], 4), 'unit' => $family[0] === 'mass' ? CourseProduct::UNIT_KG : CourseProduct::UNIT_L];
        }
        $contentFamily = $content !== null ? (self::FAMILIES[$content['unit']] ?? null) : null;
        if ($unit !== CourseProduct::UNIT_PIECE || $content === null || $contentFamily === null || $content['quantity'] <= 0) {
            return null;
        }

        return ['price' => round($unitPrice / ($content['quantity'] * $contentFamily[1] / 1000.0), 4), 'unit' => $contentFamily[0] === 'mass' ? CourseProduct::UNIT_KG : CourseProduct::UNIT_L];
    }

    /**
     * Prix ramene a l'unite de comparaison d'un type de produit, pour que tous ses articles se lisent dans
     * la meme unite quelle que soit la facon dont l'enseigne les vend:
     *  - "kg" ou "l": par le contenu total du paquet (un fromage de 250 g a 3,00 € vaut 12,00 € le kilo);
     *  - "unit": a l'unite, le prix divise par le nombre d'unites du paquet (une boite de 6 oeufs a 1,80 € vaut 0,30 €
     *    l'oeuf). Sans nombre d'unites: un paquet vaut 1 unite quand l'unite n'a pas de nom propre (« pièce »: un
     *    agenda a 7,99 € vaut 7,99 € la piece); quand elle est nommee (oeuf, couche), le nombre manque et le prix ne se
     *    ramene pas (rien n'est suppose);
     *  - "piece": ancien reglage « à la pièce », lu comme "unit" sans nom d'unite;
     *  - aucune unite choisie: au kilo ou au litre si le contenu le permet, sinon tel que vendu; avec $byCount
     *    (severalCounts()), un paquet au nombre d'unites connu est alors ramene a l'unite.
     *
     * @param array{quantity: float, unit: string}|null $content contenu total d'un paquet
     * @return array{price: float, unit: string, label: string, exact: bool}|null null quand il manque une information
     *                                                                           (contenance, nombre d'unites) pour ramener le prix a l'unite demandee
     */
    public static function compare(float $unitPrice, string $soldUnit, ?array $content, ?float $unitCount, ?string $compareUnit, ?string $compareLabel = null, bool $byCount = false): ?array
    {
        if ($unitPrice <= 0) {
            return null;
        }
        if ($compareUnit === CourseProduct::UNIT_KG || $compareUnit === CourseProduct::UNIT_L) {
            $reference = self::reference($unitPrice, $soldUnit, $content);

            return $reference !== null && $reference['unit'] === $compareUnit
                ? ['price' => $reference['price'], 'unit' => $compareUnit, 'label' => self::label($compareUnit), 'exact' => true]
                : null;
        }
        if ($compareUnit === 'unit' || $compareUnit === CourseProduct::UNIT_PIECE) {
            if ($soldUnit !== CourseProduct::UNIT_PIECE) {
                return null;
            }
            $named = $compareUnit === 'unit' && self::isNamedUnit($compareLabel);
            $count = self::countOf($unitCount, $content);
            if ($count === null) {
                if ($named) {
                    return null;
                }
                $count = 1.0;
            }

            return ['price' => round($unitPrice / $count, 4), 'unit' => 'unit', 'label' => self::countLabel($named ? $compareLabel : null), 'exact' => true];
        }
        $reference = self::reference($unitPrice, $soldUnit, $content);
        if ($reference !== null) {
            return ['price' => $reference['price'], 'unit' => $reference['unit'], 'label' => self::label($reference['unit']), 'exact' => false];
        }
        $count = $byCount && $soldUnit === CourseProduct::UNIT_PIECE ? self::countOf($unitCount, $content) : null;
        if ($count !== null) {
            return ['price' => round($unitPrice / $count, 4), 'unit' => 'unit', 'label' => self::countLabel($compareLabel), 'exact' => false];
        }

        return ['price' => $unitPrice, 'unit' => $soldUnit, 'label' => self::label($soldUnit), 'exact' => false];
    }

    /**
     * Vrai quand des prix a la piece sans poids ni volume portent des nombres d'unites connus et differents (paquet
     * seul et lot de 3): sans unite de comparaison choisie, ils ne se comparent qu'a l'unite, jamais au paquet.
     *
     * @param iterable<array<string, mixed>> $prices prix du releve (unit, unitPrice, content, count)
     */
    public static function severalCounts(iterable $prices): bool
    {
        $counts = [];
        foreach ($prices as $price) {
            $count = $price['unit'] === CourseProduct::UNIT_PIECE && self::reference((float) $price['unitPrice'], $price['unit'], $price['content']) === null ? self::countOf($price['count'], $price['content']) : null;
            if ($count !== null) {
                $counts[number_format($count, 3, '.', '')] = true;
            }
        }

        return count($counts) > 1;
    }

    /**
     * Nombre d'unites d'un paquet, ou null. Un ancien « lot de 6 » (lu sur un libelle de ticket: « X6 ») en tient lieu.
     *
     * @param array{quantity: float, unit: string}|null $content
     */
    private static function countOf(?float $count, ?array $content): ?float
    {
        $count ??= $content !== null && $content['unit'] === CourseProduct::UNIT_PIECE ? $content['quantity'] : null;

        return $count !== null && $count > 0 ? $count : null;
    }

    /** Le meme nombre d'unites, ou aucun des deux cotes. */
    public static function sameCount(?float $a, ?float $b): bool
    {
        return $a === null || $b === null ? $a === $b : abs($a - $b) < 0.0005;
    }

    /** "12,00 € / kg", "0,30 € / œuf". */
    public static function price(float|string|null $price, string $label): string
    {
        if ($price === null || $price === '') {
            return '—';
        }

        return self::amount($price, $label) . ' / ' . $label;
    }

    /** Vrai quand l'unite comptee d'un type porte un nom propre (oeuf, couche...), autre que « pièce ». */
    public static function isNamedUnit(?string $label): bool
    {
        $label = $label !== null ? mb_strtolower(trim($label)) : '';

        return $label !== '' && !in_array($label, ['pièce', 'piece', 'pièces', 'pieces'], true);
    }

    /** Nom de l'unite comptee: celui du type de produit, « pièce » quand il n'en donne pas. */
    public static function countLabel(?string $label): string
    {
        return self::isNamedUnit($label) ? trim((string) $label) : self::PIECE_LABEL;
    }

    /** « œufs », « rouleaux de papier »: le premier mot au pluriel a partir de deux. */
    public static function plural(string $label, float $count): string
    {
        if (abs($count) < 2) {
            return $label;
        }
        [$first, $rest] = array_pad(explode(' ', $label, 2), 2, null);
        $last = mb_strtolower(mb_substr($first, -1));
        if (!in_array($last, ['s', 'x', 'z'], true)) {
            $mark = in_array(mb_strtolower(mb_substr($first, -2)), ['au', 'eu'], true) ? 'x' : 's';
            // Un mot ecrit en capitales prend une marque en capitale.
            $first .= mb_strlen($first) > 1 && $first === mb_strtoupper($first) ? mb_strtoupper($mark) : $mark;
        }

        return $rest !== null ? $first . ' ' . $rest : $first;
    }

    /**
     * Ce que contient un paquet, dit en une fois, partout ou un article est decrit:
     * « 6 × 1,15 l » (plusieurs unites et un contenu total), « 12 œufs » (un nombre d'unites seul, avec
     * le nom d'unite du type), « 250 g » (un contenu seul). Chaine vide quand rien n'est connu.
     *
     * @param float|string|null $quantity contenu total du paquet, dans $unit (g, kg, ml, l)
     */
    public static function pack(float|string|null $count, float|string|null $quantity, ?string $unit, ?string $countLabel = null): string
    {
        $count = $count !== null && $count !== '' && (float) $count > 0 ? (float) $count : null;
        $quantity = $quantity !== null && $quantity !== '' && (float) $quantity > 0 ? (float) $quantity : null;
        if ($quantity !== null && $unit === CourseProduct::UNIT_PIECE) {
            // Ancien « lot de N »: c'est un nombre d'unites.
            $count ??= $quantity;
            $quantity = null;
        }
        if ($quantity !== null && $unit !== null && isset(self::FAMILIES[$unit])) {
            return $count !== null && $count > 1
                ? self::trimmed($count, 3) . ' × ' . self::each($quantity / $count, $unit)
                : self::content($quantity, $unit);
        }
        if ($count === null || ($count == 1.0 && !self::isNamedUnit($countLabel))) {
            return '';
        }

        return self::trimmed($count, 3) . ' ' . self::plural(self::countLabel($countLabel), $count);
    }

    /**
     * Ce que l'on a pour un prix, a la suite de ce prix: « le kg », « le litre », « la tablette », « l'œuf »,
     * « les 6 œufs », « les 300 g », « les 6 × 1,15 l ». Chaine vide quand rien n'est connu.
     *
     * Un nombre decimal s'ecrit sans article: « pour 1,5 l ».
     *
     * Une unite comptee dont le genre n'est pas connu s'ecrit sans article: « pour 1 bidule ».
     *
     * @param float|string|null $quantity contenu total du paquet, dans $unit (g, kg, ml, l)
     */
    public static function phrase(float|string|null $count, float|string|null $quantity, ?string $unit, ?string $countLabel = null): string
    {
        $pack = self::pack($count, $quantity, $unit, $countLabel);
        if ($pack === '') {
            return '';
        }
        foreach ([CourseProduct::UNIT_KG => 'le kg', CourseProduct::UNIT_L => 'le litre', CourseProduct::UNIT_G => 'le gramme', CourseProduct::UNIT_ML => 'le millilitre'] as $one => $phrase) {
            if ($pack === '1 ' . self::label($one)) {
                return $phrase;
            }
        }
        $label = self::countLabel($countLabel);
        if ($pack === '1 ' . $label) {
            $article = self::definite($label);

            return $article !== null ? $article . $label : 'pour ' . $pack;
        }

        return (preg_match('/^[\d\s]+,\d/u', $pack) === 1 ? 'pour ' : 'les ') . $pack;
    }

    /** L'article defini d'une unite comptee, espace compris: « la », « le », « l' »; null quand son genre n'est pas connu. */
    private static function definite(string $label): ?string
    {
        $word = mb_strtolower((string) preg_replace('/[^\p{L}-].*$/u', '', $label));
        if (preg_match('/^[aàâäeéèêëiîïoôöuùûüœæ]/u', $word) === 1) {
            return 'l\'';
        }

        return match (true) {
            in_array($word, self::FEMININE, true) => 'la ',
            in_array($word, self::MASCULINE, true) => 'le ',
            default => null,
        };
    }

    /**
     * Nom d'un article, partout ou il est nomme: « Marque · précision · contenu ».
     *
     * Les parties absentes sont passees; sans marque ni precision, $fallback (le libelle du produit) tient lieu de nom.
     */
    public static function article(?string $brand, ?string $precision, string $pack, string $fallback = ''): string
    {
        $parts = array_values(array_filter([trim((string) $brand), trim((string) $precision)], static fn (string $part): bool => $part !== ''));
        if ($parts === [] && trim($fallback) !== '') {
            $parts[] = trim($fallback);
        }
        if ($pack !== '') {
            $parts[] = $pack;
        }

        return implode(' · ', $parts);
    }

    /** Contenu d'une unite d'un paquet: en grammes ou en millilitres sous 1 kg ou 1 l (« 330 ml », pas « 0,33 l »). */
    private static function each(float $quantity, string $unit): string
    {
        if (in_array($unit, [CourseProduct::UNIT_KG, CourseProduct::UNIT_L], true) && $quantity < 1) {
            return self::trimmed(round($quantity * 1000, 1), 1) . ' ' . self::label($unit === CourseProduct::UNIT_KG ? CourseProduct::UNIT_G : CourseProduct::UNIT_ML);
        }

        return self::trimmed(round($quantity, 3), 3) . ' ' . self::label($unit);
    }

    /** "250 g", "1,5 kg", "lot de 10". */
    public static function content(float|string|null $quantity, ?string $unit): string
    {
        if ($quantity === null || $quantity === '' || $unit === null || (float) $quantity <= 0) {
            return '';
        }

        return $unit === CourseProduct::UNIT_PIECE ? 'lot de ' . self::trimmed((float) $quantity, 0) : self::trimmed((float) $quantity, 3) . ' ' . self::label($unit);
    }

    private static function trimmed(float $value, int $decimals): string
    {
        $text = FrenchNumber::decimal($value, $decimals);

        return str_contains($text, ',') ? rtrim(rtrim($text, '0'), ',') : $text;
    }
}
