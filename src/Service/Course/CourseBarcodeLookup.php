<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\User;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Service\Course\External\CourseExternalException;
use App\Service\Course\External\CourseOpenFoodFactsClient;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Recherche de la fiche du catalogue a laquelle appartient un code-barres lu.
 *
 * Trois degres de certitude:
 *  - « sure »: le code a ete lu sur un ticket confirme d'une seule fiche, ou saisi manuellement sur elle. L'ecran
 *    l'ouvre directement.
 *  - « proposed »: le code est ecrit sur une fiche sans avoir ete lu sur un de ses tickets ni saisi manuellement (il
 *    vient alors de la recherche de Claude), ou bien Open Food Facts connait le produit et des fiches du catalogue
 *    portent un nom proche. L'ecran demande « Est-ce « … » ? » ou « Est-ce un de ces articles ? »: rien n'est rapproche
 *    seul.
 *  - « none »: ni le catalogue ni Open Food Facts ne connaissent ce code.
 *
 * Rien n'est ecrit. Seul le code-barres part vers Open Food Facts, et seulement quand il le faut: fiche
 * non trouvee avec certitude, ou fiche au contenu inconnu (ni poids, ni volume, ni nombre d'unites: celui d'Open Food
 * Facts est alors propose).
 */
final class CourseBarcodeLookup
{
    /** Nombre maximal de fiches au nom proche proposees. */
    private const NAME_CANDIDATES = 5;
    private const CONTENT_UNITS = [CourseProduct::UNIT_G, CourseProduct::UNIT_KG, CourseProduct::UNIT_ML, CourseProduct::UNIT_L];

    public function __construct(
        private readonly CourseProductRepository $products,
        private readonly CourseReceiptLineRepository $lines,
        private readonly CourseCatalog $catalog,
        private readonly CourseOpenFoodFactsClient $openFoodFacts,
        private readonly UrlGeneratorInterface $urls,
        private readonly CourseTextKey $keys,
    ) {
    }

    /** Code d'article mondial bien forme: 8, 12, 13 ou 14 chiffres, dont le dernier est la cle de controle. */
    public static function valid(string $code): bool
    {
        // Une suite de zeros a une cle juste mais ne designe aucun article.
        if (preg_match('/^(\d{8}|\d{12,14})$/', $code) !== 1 || trim($code, '0') === '') {
            return false;
        }
        $sum = 0;
        foreach (str_split(strrev(substr($code, 0, -1))) as $index => $digit) {
            $sum += (int) $digit * ($index % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === (int) $code[-1];
    }

    /** Deux ecritures du meme code (« 0123456789012 » et « 123456789012 ») designent le meme article. */
    public static function same(string $a, string $b): bool
    {
        return $a !== '' && $b !== '' && ltrim($a, '0') === ltrim($b, '0');
    }

    /** L'autre fiche active du catalogue qui porte deja ce code, sous l'une ou l'autre de ses ecritures. */
    public function holder(User $user, CourseProduct $except, string $code): ?CourseProduct
    {
        foreach ($this->products->findActiveForUser($user) as $other) {
            if ($other !== $except && self::same((string) $other->getBarcode(), $code)) {
                return $other;
            }
        }

        return null;
    }

    /**
     * Pour chacun de ces codes, l'article actif qui le porte (rien pour un code que personne ne porte).
     *
     * @param list<string> $codes
     *
     * @return array<string, CourseProduct> par code, tel qu'il est donne
     */
    public function holders(User $user, array $codes): array
    {
        $codes = array_filter(array_unique($codes), static fn (string $code): bool => $code !== '');
        $found = [];
        foreach ($codes !== [] ? $this->products->findActiveForUser($user) : [] as $product) {
            foreach ($codes as $code) {
                if (self::same((string) $product->getBarcode(), $code)) {
                    $found[$code] ??= $product;
                }
            }
        }

        return $found;
    }

    /**
     * @return array{code: string, valid: bool, found: bool, certainty: string, product: array<string, mixed>|null, candidates: list<array<string, mixed>>, off: array<string, mixed>|null, offUnavailable: bool, error: ?string}
     */
    public function lookup(User $user, string $code): array
    {
        $valid = self::valid($code);
        $key = $this->keys->ofBarcode((int) $user->getId(), $code);
        $read = $key !== null ? $this->lines->productsReadWithBarcode($user, $key) : [];
        $sure = [];
        $carried = [];
        foreach ($key !== null ? $this->products->findActiveByBarcode($user, $key, $read) : [] as $product) {
            $carries = self::same((string) $product->getBarcode(), $code);
            if (in_array($product->getId(), $read, true) || ($carries && $product->getBarcodeSource() === CourseProduct::BARCODE_SOURCE_USER)) {
                // Lu sur un de ses tickets, ou saisi manuellement sur la fiche.
                $sure[] = $product;
            } elseif ($carries) {
                $carried[] = $product;
            }
        }

        $product = count($sure) === 1 ? $this->describe($user, $sure[0]) : null;
        $candidates = $product === null ? array_map(fn (CourseProduct $one): array => $this->describe($user, $one), [...$sure, ...$carried]) : [];

        $off = null;
        $unavailable = false;
        $error = null;
        if ($valid && ($product === null || $product['sizeMissing'])) {
            try {
                $off = $this->offRecord($this->openFoodFacts->product($code));
            } catch (CourseExternalException $exception) {
                $unavailable = true;
                $error = $exception->getMessage();
            }
        }
        if ($product === null && $off !== null) {
            $known = array_column($candidates, 'publicId');
            foreach ($this->byName($user, trim($off['name'] . ' ' . $off['brand'])) as $near) {
                if (!in_array($near['publicId'], $known, true)) {
                    $candidates[] = $near;
                }
            }
        }
        $certainty = $product !== null ? 'sure' : ($candidates !== [] || $off !== null ? 'proposed' : 'none');

        return [
            'code' => $code,
            'valid' => $valid,
            'found' => $certainty !== 'none',
            'certainty' => $certainty,
            'product' => $product,
            'candidates' => $candidates,
            'off' => $off,
            'offUnavailable' => $unavailable,
            'error' => $error,
        ];
    }

    /**
     * Une fiche, telle que l'ecran du lecteur de code-barres la montre.
     *
     * @return array<string, mixed>
     */
    public function describe(User $user, CourseProduct $product): array
    {
        $key = $this->catalog->keyOf($product);
        $entry = $this->catalog->entry($user, $key);
        $article = null;
        foreach ($entry['articles'] ?? [] as $candidate) {
            if ($candidate['id'] === $product->getPublicId()) {
                $article = $candidate;
            }
        }
        $size = (string) ($article['contentText'] ?? '');

        return [
            'key' => $key,
            'publicId' => $product->getPublicId(),
            'name' => (string) ($entry['name'] ?? $article['name'] ?? ''),
            'label' => (string) ($article['name'] ?? ''),
            'brand' => $article['brand'] ?? null,
            'family' => $entry['familyName'] ?? null,
            'size' => $size !== '' ? $size : null,
            'sizeMissing' => $size === '',
            'hasPicture' => ($entry['image'] ?? null) !== null,
            'image' => $entry['image'] ?? null,
            'barcode' => $product->getBarcode(),
            'cardUrl' => $this->urls->generate('app_courses_card', ['key' => $key]),
            'editUrl' => $this->urls->generate('app_courses_product_edit', ['publicId' => $product->getPublicId()]),
        ];
    }

    /**
     * La fiche d'Open Food Facts, avec sa contenance deja analysee quand elle est exploitable (poids ou volume).
     *
     * @param array{barcode:string, name:?string, nameFr:?string, nameDe:?string, brand:?string, quantity:?string, image:?string}|null $record
     * @return array{name: string, brand: string, quantity: ?string, sizeValue: ?float, sizeUnit: ?string, sizeText: ?string, imageUrl: ?string}|null
     */
    private function offRecord(?array $record): ?array
    {
        $name = $record !== null ? (string) ($record['nameFr'] ?? $record['name'] ?? '') : '';
        if ($record === null || ($name === '' && $record['brand'] === null)) {
            return null;
        }
        $parsed = $record['quantity'] !== null ? CourseContentParser::parseRecord($record['quantity']) : null;
        $usable = $parsed !== null && in_array($parsed['unit'], self::CONTENT_UNITS, true);

        return [
            'name' => $name,
            'brand' => (string) $record['brand'],
            'quantity' => $record['quantity'],
            'sizeValue' => $usable ? $parsed['quantity'] : null,
            'sizeUnit' => $usable ? $parsed['unit'] : null,
            'sizeText' => $usable ? CourseUnits::content($parsed['quantity'], $parsed['unit']) : null,
            'imageUrl' => $record['image'],
        ];
    }

    /**
     * Fiches du catalogue dont le nom reprend l'essentiel des mots du nom donne, les plus proches d'abord.
     *
     * @return list<array<string, mixed>>
     */
    private function byName(User $user, string $name): array
    {
        $words = self::words($name);
        if ($words === []) {
            return [];
        }
        $scored = [];
        foreach ($this->catalog->build($user)['entries'] as $entry) {
            foreach ($entry['articles'] as $article) {
                $own = self::words($entry['name'] . ' ' . $article['name'] . ' ' . ($article['brand'] ?? ''));
                $entryWords = self::words($entry['name']);
                if ($own === [] || $entryWords === []) {
                    continue;
                }
                // Tous les mots du nom usuel se retrouvent dans le nom cherche, et au moins la moitie du nom cherche
                // dans la fiche.
                $shared = count(array_intersect($words, $own));
                if (array_diff($entryWords, $words) !== [] || $shared * 2 < count($words)) {
                    continue;
                }
                $scored[] = [$shared / count($words), (int) $article['recent'], $article['product']];
            }
        }
        usort($scored, static fn (array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);

        return array_map(fn (array $row): array => $this->describe($user, $row[2]), array_slice($scored, 0, self::NAME_CANDIDATES));
    }

    /** @return list<string> mots d'au moins trois lettres, sans majuscule ni accent, au singulier approximatif */
    private static function words(string $text): array
    {
        $words = [];
        foreach (preg_split('/[^a-z0-9]+/', CourseProductOrganizer::key($text)) ?: [] as $word) {
            if (strlen($word) >= 3 && !ctype_digit($word)) {
                $words[] = strlen($word) > 3 ? rtrim($word, 's') : $word;
            }
        }

        return array_values(array_unique($words));
    }
}
