<?php

namespace App\Service\Course;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\User;
use App\Repository\CoursePriceObservationRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CoursePriceSurveyFormat as Format;
use App\Service\FrenchNumber;

/**
 * Ce qu'un releve de prix rempli donnerait, ligne par ligne (preview(), n'ecrit rien), puis l'enregistrement des
 * lignes gardees par l'utilisateur en « prix vus en rayon » (record(), par CourseShelfPrices).
 *
 * Etat d'une ligne:
 *  - ok: prete, cochee d'office;
 *  - check: a verifier, decochee d'office, que l'utilisateur peut cocher;
 *  - blocked: ne peut pas etre enregistree;
 *  - same: ce prix est deja enregistre pour cet article, ce magasin et ce jour.
 *
 * @phpstan-import-type Survey from CoursePriceSurveyReader
 * @phpstan-type SurveyOld array{price: float, normal: float, unit: string, lines: list<string>, promo: ?string, date: \DateTimeImmutable, source: string}
 * @phpstan-type SurveyLine array{key: string, state: string, type: string, article: string, store: string, product: ?CourseProduct, storeEntity: ?\App\Entity\CourseStore, price: ?float, raw: string, unit: string, date: ?\DateTimeImmutable, old: ?SurveyOld, variation: ?float, replaces: ?float, reasons: list<string>, notes: list<string>}
 * @phpstan-type SurveyPreview array{lines: list<SurveyLine>, warnings: list<string>, dates: list<array{store: string, date: ?\DateTimeImmutable, given: bool}>}
 */
final class CoursePriceSurveyImporter
{
    /** Ecart avec l'ancien prix (en plus ou en moins) au-dela duquel une ligne est a verifier. */
    public const VARIATION = 0.30;
    private const MAX_PRICE = 9999;
    private const OLD_DAYS = 365;

    public function __construct(
        private readonly CourseProductRepository $products,
        private readonly CourseStoreRepository $stores,
        private readonly CoursePriceObservationRepository $observations,
        private readonly CoursePriceBook $book,
        private readonly CourseArticles $articles,
        private readonly CourseShelfPrices $shelf,
        private readonly CourseCatalog $catalog,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    /**
     * Les magasins dont le fichier porte des prix sans dire leur date: elle se demande avant l'apercu.
     *
     * @param Survey $survey
     *
     * @return array<string, string> nom du magasin, par identifiant public
     */
    public function undated(User $user, array $survey): array
    {
        if ($survey['account'] !== Format::account($user)) {
            return [];
        }
        $undated = [];
        foreach ($survey['stores'] as $index => $column) {
            if ($column['date'] !== null || !self::hasPrices($survey, $index)) {
                continue;
            }
            $store = $this->stores->findOneForUserByPublicId($user, $column['id']);
            if ($store !== null && !$store->isArchived()) {
                $undated[$column['id']] = (string) $this->encryption->decrypt($store->getEncryptedName());
            }
        }

        return $undated;
    }

    /**
     * @param Survey                             $survey
     * @param \DateTimeImmutable                 $today  aucun releve ne peut etre date d'apres ce jour
     * @param array<string, \DateTimeImmutable> $chosen date choisie a l'ecran, par identifiant de magasin: elle ne vaut
     *                                                   que pour un magasin dont le fichier ne donne pas la date
     *
     * @return SurveyPreview
     */
    public function preview(User $user, array $survey, \DateTimeImmutable $today, array $chosen = []): array
    {
        $products = [];
        foreach ($this->products->findAllForUser($user) as $product) {
            $products[$product->getPublicId()] = $product;
        }
        $stores = [];
        foreach ($this->stores->findBy(['user' => $user]) as $store) {
            $stores[$store->getPublicId()] = $store;
        }
        $latest = $this->book->latest($user)['products'];
        $shelf = [];
        $elsewhere = [];
        foreach ($this->observations->findBySource($user, CoursePriceObservation::SOURCE_SHELF) as $seen) {
            $shelf[$seen->getProduct()?->getId() . '|' . $seen->getStore()?->getId() . '|' . $seen->getObservedOn()->format('Y-m-d')] = $seen;
            // Du plus recent au plus ancien: le premier garde est le dernier releve a ce prix.
            $elsewhere[self::priceKey((int) $seen->getProduct()?->getId(), (int) $seen->getStore()?->getId(), Format::unit($seen->getUnit()), Format::price($seen->getUnitPrice(), $seen->getUnit()))][] = $seen->getObservedOn();
        }

        $foreign = $survey['account'] !== Format::account($user);
        $dates = [];
        $columns = [];
        foreach ($survey['stores'] as $index => $column) {
            $store = $foreign ? null : ($stores[$column['id']] ?? null);
            $name = $store !== null ? $this->encryption->decrypt($store->getEncryptedName()) : $column['name'];
            $date = $column['date'] === null ? ($chosen[$column['id']] ?? null) : CoursePriceSurveyReader::date($column['date']);
            $blocked = match (true) {
                $store === null => 'Magasin inconnu dans votre compte',
                $store->isArchived() => 'Magasin archivé',
                $date === null && $column['date'] === null => 'Date du relevé à indiquer',
                $date === null => 'Date du relevé illisible (« ' . self::raw($column['date']) . ' ») : corrigez-la dans le fichier',
                $date > $today => 'Date du relevé à venir (' . $date->format('d/m/Y') . ')',
                default => null,
            };
            $reasons = [];
            if (!$column['intact']) {
                $reasons[] = 'Le nom du magasin (« ' . $column['name'] . ' ») n\'est plus celui écrit à l\'origine au-dessus de cette colonne';
            }
            if ($column['moved']) {
                $reasons[] = 'Colonne déplacée dans le fichier';
            }
            if ($date !== null && $date < $today->modify('-' . self::OLD_DAYS . ' days')) {
                $reasons[] = 'Relevé daté de plus d\'un an';
            }
            $columns[] = ['store' => $store, 'name' => $name, 'date' => $date, 'blocked' => $blocked, 'reasons' => $reasons];
            if ($column['date'] !== null || self::hasPrices($survey, $index)) {
                $dates[] = ['store' => $name, 'date' => $date, 'given' => $column['date'] !== null];
            }
        }

        $seen = [];
        foreach ($survey['rows'] as $row) {
            foreach (array_keys($row['cells']) as $index) {
                $pair = $row['id'] . '|' . $survey['stores'][$index]['id'];
                $seen[$pair] = ($seen[$pair] ?? 0) + 1;
            }
        }

        $lines = [];
        $repeated = [];
        $repeats = 0;
        foreach ($survey['rows'] as $row) {
            $product = $foreign || $row['id'] === null ? null : ($products[$row['id']] ?? null);
            [$type, $article] = $product !== null ? $this->names($product) : [trim((string) preg_replace('/\s+/u', ' ', $row['label'])) ?: 'Ligne ' . $row['line'] . ' du fichier', ''];
            foreach ($row['cells'] as $index => $cell) {
                $column = $columns[$index];
                $store = $column['store'];
                $read = CoursePriceSurveyReader::price($cell);
                $price = $read !== null ? round($read, 2) : null;
                $blocked = array_values(array_filter([
                    $column['blocked'],
                    match (true) {
                        $row['id'] === null => 'Ligne ajoutée à la main ou sans identifiant : article inconnu',
                        $product === null => 'Article inconnu dans votre compte',
                        $product->isArchived() => 'Article archivé',
                        !in_array($row['unit'], Format::UNITS, true) => 'Unité du prix illisible',
                        default => null,
                    },
                    match (true) {
                        $cell['formula'] => 'La case contient une formule : écrivez le prix lui-même',
                        $price === null => 'Prix illisible',
                        $price <= 0 => 'Prix nul ou négatif',
                        $price > self::MAX_PRICE => 'Prix trop élevé pour être vrai (une date, peut-être)',
                        default => null,
                    },
                    $row['id'] !== null && ($seen[$row['id'] . '|' . $survey['stores'][$index]['id']] ?? 0) > 1 ? 'Le même article a plusieurs prix pour ce magasin dans le fichier' : null,
                ]));
                $reasons = $column['reasons'];
                if ($row['id'] !== null && !$row['intact']) {
                    $reasons[] = 'Le texte de la ligne (« ' . trim((string) preg_replace('/\s+/u', ' ', $row['label'])) . ' ») n\'est plus celui écrit à l\'origine pour cet article';
                }
                if ($row['moved']) {
                    $reasons[] = 'Ligne déplacée dans le fichier';
                }
                if ($read !== null && $price !== null && abs($read - $price) >= 0.0005) {
                    $reasons[] = 'Plus de deux décimales : arrondi à ' . FrenchNumber::money($price);
                }

                $old = null;
                $variation = null;
                $replaces = null;
                $notes = [];
                $date = $column['date'];
                if ($product !== null && $store !== null) {
                    $last = $latest[(int) $product->getId()][(int) $store->getId()] ?? null;
                    if ($last !== null) {
                        $old = CoursePriceSurveyBuilder::old($last, $this->comparison($user, $product)) + ['date' => $last['date'], 'source' => $last['source']];
                    }
                    if ($old !== null && $price !== null && $price > 0) {
                        if ($old['unit'] !== $row['unit']) {
                            $reasons[] = 'L\'ancien prix est pour ' . Format::unitText($old['unit']) . ', celui-ci pour ' . Format::unitText($row['unit']);
                        } elseif ($old['normal'] > 0) {
                            $variation = $price / $old['normal'] - 1;
                            if (abs($variation) > self::VARIATION + 0.00001) {
                                $reasons[] = sprintf('Écart de plus de %d %% avec l\'ancien prix', (int) round(self::VARIATION * 100));
                            }
                        }
                    }
                    if ($date !== null) {
                        $same = $shelf[$product->getId() . '|' . $store->getId() . '|' . $date->format('Y-m-d')] ?? null;
                        if ($same !== null) {
                            $replaces = Format::price($same->getUnitPrice(), $same->getUnit());
                            if ($price !== null && $same->getUnit() === $row['unit'] && abs($same->getUnitPrice() - $price) < 0.005) {
                                $notes[] = 'Déjà enregistré à ce prix pour ce jour';
                            } else {
                                $notes[] = 'Remplace le prix vu en rayon déjà enregistré pour ce jour (' . FrenchNumber::money($replaces) . ')';
                            }
                        }
                        if ($last !== null && $last['source'] === CoursePriceObservation::SOURCE_OFFER) {
                            $notes[] = 'Une offre saisie est en cours : elle reste le prix utilisé jusqu\'à sa fin';
                        } elseif ($last !== null && ($last['date']->format('Y-m-d') > $date->format('Y-m-d') || ($last['date']->format('Y-m-d') === $date->format('Y-m-d') && in_array($last['source'], [CoursePriceObservation::SOURCE_TICKET, CoursePriceObservation::SOURCE_WEB], true)))) {
                            $notes[] = 'Un prix du ' . $last['date']->format('d/m/Y') . ' est déjà connu : c\'est lui qui reste le dernier prix';
                        }
                    }
                }
                if ($blocked === [] && $replaces === null && $product !== null && $store !== null && $price !== null && $date !== null) {
                    $other = $elsewhere[self::priceKey((int) $product->getId(), (int) $store->getId(), $row['unit'], $price)][0] ?? null;
                    if ($other !== null) {
                        $notes[] = 'Le même prix est déjà enregistré à une autre date, le ' . $other->format('d/m/Y');
                        $repeated[$other->format('Y-m-d')] = $other->format('d/m/Y');
                        ++$repeats;
                    }
                }
                $already = $blocked === [] && $replaces !== null && ($notes[0] ?? '') === 'Déjà enregistré à ce prix pour ce jour';
                $lines[] = [
                    'key' => $cell['ref'],
                    'state' => match (true) {
                        $blocked !== [] => 'blocked',
                        $already => 'same',
                        $reasons !== [] => 'check',
                        default => 'ok',
                    },
                    'type' => $type,
                    'article' => $article,
                    'store' => $column['name'],
                    'product' => $product,
                    'storeEntity' => $store,
                    'price' => $price,
                    'raw' => self::raw($cell),
                    'unit' => $row['unit'],
                    'date' => $date,
                    'old' => $old,
                    'variation' => $variation,
                    'replaces' => $replaces,
                    'reasons' => [...$blocked, ...$reasons],
                    'notes' => $notes,
                ];
            }
        }

        $warnings = $this->warnings($survey, $foreign);
        if ($repeats > 0) {
            ksort($repeated);
            $warnings[] = ($repeats > 1 ? $repeats . ' prix de ce fichier sont déjà enregistrés, au même montant, à une autre date' : 'Un prix de ce fichier est déjà enregistré, au même montant, à une autre date')
                . ' (' . implode(', ', $repeated) . '). Si c\'est le même relevé, reprenez cette date pour ne pas l\'enregistrer deux fois.';
        }

        return ['lines' => $lines, 'warnings' => $warnings, 'dates' => $dates];
    }

    /**
     * Enregistre les lignes gardees. Une ligne bloquee ou deja enregistree ne l'est jamais, meme demandee.
     *
     * @param SurveyPreview $preview
     * @param list<string>  $keys cases gardees par l'utilisateur
     *
     * @return array{recorded: int, replaced: int}
     */
    public function record(User $user, array $preview, array $keys): array
    {
        $kept = array_fill_keys($keys, true);
        $prices = [];
        $replaced = 0;
        foreach ($preview['lines'] as $line) {
            if (!isset($kept[$line['key']]) || !in_array($line['state'], ['ok', 'check'], true) || $line['product'] === null || $line['storeEntity'] === null || $line['price'] === null || $line['date'] === null) {
                continue;
            }
            $prices[] = ['product' => $line['product'], 'store' => $line['storeEntity'], 'price' => $line['price'], 'unit' => $line['unit'], 'on' => $line['date']];
            $replaced += $line['replaces'] !== null ? 1 : 0;
        }
        $this->shelf->recordMany($user, $prices);
        $this->catalog->reset();

        return ['recorded' => count($prices), 'replaced' => $replaced];
    }

    /**
     * @param Survey $survey
     *
     * @return list<string>
     */
    private function warnings(array $survey, bool $foreign): array
    {
        $warnings = [];
        if ($foreign) {
            $warnings[] = 'Ce fichier a été préparé depuis un autre compte : aucun de ses prix ne peut être enregistré ici.';
        }
        $articles = count(array_unique(array_filter(array_column($survey['rows'], 'id'), static fn (?string $id): bool => $id !== null)));
        $missing = $survey['articles'] - $articles;
        if ($missing > 0) {
            $warnings[] = $missing > 1 ? $missing . ' articles du fichier d\'origine n\'y sont plus (lignes supprimées) : rien ne sera enregistré pour eux.' : 'Un article du fichier d\'origine n\'y est plus (ligne supprimée) : rien ne sera enregistré pour lui.';
        }
        $missing = $survey['storeCount'] - count(array_unique(array_column($survey['stores'], 'id')));
        if ($missing > 0) {
            $warnings[] = $missing > 1 ? $missing . ' magasins du fichier d\'origine n\'y sont plus (colonnes supprimées) : rien ne sera enregistré pour eux.' : 'Un magasin du fichier d\'origine n\'y est plus (colonne supprimée) : rien ne sera enregistré pour lui.';
        }

        return $warnings;
    }

    /** @param Survey $survey */
    private static function hasPrices(array $survey, int $index): bool
    {
        foreach ($survey['rows'] as $row) {
            if (isset($row['cells'][$index])) {
                return true;
            }
        }

        return false;
    }

    private static function priceKey(int $product, int $store, string $unit, float $price): string
    {
        return implode('|', [$product, $store, $unit, number_format($price, 2, '.', '')]);
    }

    /** @return array{string, string} type de produit, article */
    private function names(CourseProduct $product): array
    {
        $group = $product->getGroup();
        $grouped = $group !== null && !$group->isArchived();

        return [$grouped ? (string) $this->encryption->decrypt($group->getEncryptedName()) : $this->articles->name($product), $this->articles->label($product)];
    }

    /** @return array{compareUnit: ?string, compareLabel: ?string, byCount: bool} */
    private function comparison(User $user, CourseProduct $product): array
    {
        $group = $product->getGroup();
        $grouped = $group !== null && !$group->isArchived();

        return ['compareUnit' => $grouped ? $group->getCompareUnit() : $product->getCompareUnit(), 'compareLabel' => $this->articles->unitLabel($product), 'byCount' => $this->catalog->entry($user, $this->catalog->keyOf($product))['byCount'] ?? false];
    }

    /** @param array{ref: string, value: float|string, formula: bool}|null $cell */
    private static function raw(?array $cell): string
    {
        if ($cell === null) {
            return '';
        }

        return mb_substr(is_float($cell['value']) ? str_replace('.', ',', (string) $cell['value']) : $cell['value'], 0, 40);
    }
}
