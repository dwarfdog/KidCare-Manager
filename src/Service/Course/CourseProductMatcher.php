<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseProductAlias;
use App\Entity\CourseStore;
use App\Entity\CourseStoreAlias;
use App\Entity\User;
use App\Model\CourseLineProposal;
use App\Repository\CourseProductAliasRepository;
use App\Repository\CourseProductRepository;
use App\Service\BankEncryptionService;
use App\Service\FrenchNumber;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Auto-association d'une ligne de ticket a un App\Entity\CourseProduct du catalogue.
 *
 * Un meme produit peut porter un libelle different d'un magasin a l'autre (ex: "GELATINE VAHINE ST 9 FEUILLES" chez
 * Super U): l'alias appris (App\Entity\CourseProductAlias) est donc rattache au magasin du ticket, pas seulement au
 * compte. Si le magasin du ticket n'est pas encore identifie, aucun alias de magasin n'est consulte: restent le
 * code-barres, le nom de l'article et les libelles deja vus. Meme principe que App\Service\BankCategoryRuleMatcher
 * (apprentissage par confirmation, sans modele statistique). L'ecran de relecture permet de corriger ou de creer le
 * produit; un ticket confirme sans relecture n'y passe pas.
 *
 * Niveaux de confiance (candidates()):
 *  - sur (seul admis quand un ticket est confirme sans relecture, matchExact()): meme code-barres, libelle deja associe
 *    a l'article dans ce magasin, libelle identique au nom d'un article et d'un seul (deux articles du meme nom, la
 *    bouteille et le pack, ne sont pas departages automatiquement);
 *  - a verifier (l'article est preselectionne a la relecture, avec la mention « à vérifier »):
 *      (a) le meme libelle deja vu pour cet article dans un autre magasin de la meme enseigne;
 *      (b) un libelle tres proche (note d'au moins PRESELECT, App\Service\Course\CourseLabelSimilarity)
 *          d'un libelle deja vu pour cet article dans la meme enseigne;
 *      (c) un libelle tres proche (note d'au moins PRESELECT_NAME) du nom ou du nom allemand de l'article;
 *    et seulement si un seul article est dans ce cas: deux articles a egalite ne sont que proposes;
 *  - propose (liste en premier dans le choix de l'article, jamais preselectionne): un libelle proche (note d'au moins
 *    SUGGEST) d'un libelle connu, dans la meme enseigne d'abord, puis dans les autres (une autre enseigne ne
 *    preselectionne jamais, meme a libelle identique: le meme libelle y designe souvent une autre marque), du nom
 *    allemand, du type et de la marque de l'article; ou un nom d'article qui figure en mots entiers dans le libelle.
 * Deux tailles connues et differentes ne sont jamais rapprochees (voir CourseLabelSimilarity).
 *
 * Libelle partage: quand plusieurs articles portent le meme libelle dans l'enseigne (la bouteille et le pack d'une meme
 * eau, achetes sous « ST YORRE EAU GAZEU.. »), ce libelle n'est sur pour aucun, ni par le magasin ni par le nom (seul
 * le code-barres reste sur). Le prix de la ligne designe l'un d'eux, « à vérifier », quand il les departage nettement
 * (separatedByPrice(): lui seul est a 25 % de son dernier prix, et le dernier prix des autres est connu); sinon aucun
 * n'est preselectionne. Un ticket qui porte une telle ligne n'est pas confirme sans relecture (ambiguous()).
 */
final class CourseProductMatcher implements ResetInterface
{
    /**
     * Note a partir de laquelle un libelle proche, dans la meme enseigne, preselectionne l'article (« à vérifier »).
     */
    public const PRESELECT = 0.90;
    /** Meme chose pour un libelle proche du nom ou du nom allemand de l'article. */
    public const PRESELECT_NAME = 0.93;
    /** Note a partir de laquelle un article est propose. */
    public const SUGGEST = 0.60;
    /** Ecart de force sous lequel deux articles « à vérifier » sont a egalite: aucun n'est preselectionne. */
    private const TIE = 0.05;
    /** Nombre de propositions gardees par ligne. */
    private const KEPT = 6;

    public function __construct(
        private readonly CourseProductAliasRepository $aliases,
        private readonly CourseProductRepository $products,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
        private readonly ?CoursePriceBook $book = null,
    ) {
    }

    /**
     * L'ouvrier de la file garde les services d'un travail a l'autre, mais pas les entites: rien de lu pendant un
     * travail ne sert au suivant.
     */
    public function reset(): void
    {
        $this->pending = $this->primed = [];
        $this->memo = null;
    }

    /**
     * Le catalogue tel que les rapprochements le lisent: chaque article avec son nom et les textes auxquels
     * un libelle de ticket peut ressembler (libelles deja vus, par magasin; nom; nom allemand; type et marque).
     *
     * @return array<int, array{product: CourseProduct, normalizedName: string, texts?: list<array<string, mixed>>, last?: array<string, float>}>
     */
    public function buildCatalog(User $user, bool $labels = true): array
    {
        // Entre prime() et forget(), le catalogue d'un compte n'est construit qu'une fois (l'ecran de relecture le
        // demande pour les rapprochements surs puis pour les candidats).
        $memo = (int) $user->getId() . ($labels ? '|labels' : '|names');
        if ($this->memo !== null && isset($this->memo[$memo])) {
            return $this->memo[$memo];
        }
        $catalog = [];
        $rank = [];
        $typeNames = [];
        foreach ($this->products->findActiveForUser($user) as $product) {
            $name = (string) $this->encryption->decrypt($product->getEncryptedName());
            $texts = [self::text($name, 'name')];
            $german = $product->getEncryptedGermanName() !== null ? trim((string) $this->encryption->decrypt($product->getEncryptedGermanName())) : '';
            if ($german !== '') {
                $texts[] = self::text($german, 'german');
            }
            // Type et marque (« Eau gazeuse Saint-Yorre bouteille »), avec la taille de la fiche.
            $group = $product->getGroup() !== null && !$product->getGroup()->isArchived() ? $product->getGroup() : null;
            $brand = $product->getEncryptedBrand() !== null ? trim((string) $this->encryption->decrypt($product->getEncryptedBrand())) : '';
            if ($group !== null && $brand !== '') {
                $precision = $product->getEncryptedPrecision() !== null ? trim((string) $this->encryption->decrypt($product->getEncryptedPrecision())) : '';
                // Le nom d'un type est dechiffre une fois, pas une fois par article.
                $typeNames[spl_object_id($group)] ??= (string) $this->encryption->decrypt($group->getEncryptedName());
                $display = trim($typeNames[spl_object_id($group)] . ' ' . $brand . ' ' . $precision);
                $texts[] = ['kind' => 'display', 'shown' => $display, 'normalized' => CourseStoreAlias::normalize($display), 'parsed' => CourseLabelSimilarity::parseWith($display, $product->getUnitCount(), CoursePriceBook::productContent($product)), 'chain' => null, 'storeId' => null, 'storeName' => null];
            }
            $rank[spl_object_id($product)] = count($catalog);
            $catalog[] = ['product' => $product, 'normalizedName' => CourseStoreAlias::normalize($name), 'texts' => $texts];
        }
        if ($labels && $this->book !== null && $catalog !== []) {
            // Les libelles lus sur les tickets confirmes, avec le magasin ou chacun a ete vu.
            $seen = [];
            foreach ($this->book->points($user) as $point) {
                $index = $rank[spl_object_id($point['product'])] ?? null;
                $store = $point['store'];
                $label = trim((string) $point['label']);
                if ($index === null || $store === null || $label === '') {
                    continue;
                }
                $normalized = CourseStoreAlias::normalize($label);
                $key = $index . '|' . $store->getId() . '|' . $normalized;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $storeName = (string) $point['storeName'];
                $catalog[$index]['texts'][] = self::text($label, 'label', CourseChains::key(CourseChains::of($store, $storeName)), (int) $store->getId(), $storeName);
            }
            // Dernier prix normal de chaque article par unite de vente (les achats sont lus du plus ancien au plus
            // recent): il departage deux articles qui portent le meme libelle (la bouteille et le pack).
            foreach ($this->book->points($user) as $point) {
                $index = $rank[spl_object_id($point['product'])] ?? null;
                if ($index !== null && $point['unitPrice'] > 0) {
                    $catalog[$index]['last'][(string) $point['unit']] = (float) $point['unitPrice'];
                }
            }
        }
        if ($this->memo !== null) {
            $this->memo[$memo] = $catalog;
        }

        return $catalog;
    }

    /**
     * Un texte auquel un libelle de ticket peut ressembler. kind: « label » (libelle deja vu sur un ticket, avec son
     * enseigne et son magasin), « name » (nom de l'article), « german » (nom allemand), « display » (type et marque).
     *
     * @return array{kind: string, shown: string, normalized: string, parsed: array<string, mixed>, chain: ?string, storeId: ?int, storeName: ?string}
     */
    public static function text(string $shown, string $kind, ?string $chain = null, ?int $storeId = null, ?string $storeName = null): array
    {
        return ['kind' => $kind, 'shown' => $shown, 'normalized' => CourseStoreAlias::normalize($shown), 'parsed' => CourseLabelSimilarity::parse($shown), 'chain' => $chain, 'storeId' => $storeId, 'storeName' => $storeName];
    }

    /** @var array<string, CourseProductAlias> alias appris pendant la requete en cours, pas encore enregistres */
    private array $pending = [];

    /**
     * L'article a preselectionner pour une ligne: le rapprochement sur, sinon le seul rapprochement « à vérifier »
     * (regles en tete de classe).
     *
     * Une simple proposition ne preselectionne rien.
     *
     * @param array<int, array{product: CourseProduct, normalizedName: string, texts?: list<array<string, mixed>>}> $catalog
     * @param string|null                                                                                           $chain enseigne lue sur le ticket, quand le magasin n'est pas encore connu
     * @param float|null                                                                                            $unitPrice prix normal a l'unite de la ligne: il departage deux articles du meme libelle
     */
    public function match(User $user, string $rawLabel, array $catalog, ?CourseStore $store, ?string $barcode = null, ?string $chain = null, ?float $unitPrice = null, string $unit = CourseProduct::UNIT_PIECE): ?CourseProduct
    {
        $first = $this->candidates($user, $rawLabel, $catalog, $store, $barcode, $chain, null, $unitPrice, $unit)[0] ?? null;

        return $first !== null && $first->preselects() ? $first->article : null;
    }

    /**
     * Index d'un catalogue pour candidates(): a construire une fois quand on cherche les candidats de plusieurs lignes
     * (un ticket entier).
     *
     * Sans lui, chaque ligne est comparee a tous les articles.
     *
     * @param array<int, array{product: CourseProduct, normalizedName: string, texts?: list<array<string, mixed>>}> $catalog
     *
     * @return array<string, list<int>> cle de tri rapide (App\Service\Course\CourseLabelSimilarity::parse()) -> rangs des articles
     */
    public static function index(array $catalog): array
    {
        $index = [];
        foreach ($catalog as $rank => $entry) {
            $keys = [];
            foreach ($entry['texts'] ?? [self::text($entry['normalizedName'], 'name')] as $text) {
                $keys += self::keys($text['parsed'], $text['normalized']);
            }
            foreach (array_keys($keys) as $key) {
                $index[$key][] = $rank;
            }
        }

        return $index;
    }

    /**
     * Cles sous lesquelles un texte est range: deux textes sans cle commune ne se ressemblent pas.
     *
     * @param array<string, mixed> $parsed
     *
     * @return array<string, true>
     */
    private static function keys(array $parsed, string $normalized): array
    {
        $keys = ['=' . $parsed['compact'] => true, '~' . $normalized => true];
        foreach (array_keys($parsed['keys']) as $key) {
            $keys['k' . $key] = true;
        }

        return $keys;
    }

    /**
     * Les articles du catalogue auxquels ce libelle peut correspondre, du plus sur au moins sur, chacun avec sa raison
     * et sa force, KEPT au plus.
     *
     * Regles en tete de classe.
     *
     * @param array<int, array{product: CourseProduct, normalizedName: string, texts?: list<array<string, mixed>>}> $catalog
     * @param array<string, list<int>>|null                                                                         $index index($catalog), pour plusieurs lignes
     * @param float|null                                                                                            $unitPrice prix normal a l'unite de la ligne, dans l'unite de vente $unit
     *
     * @return list<CourseLineProposal>
     */
    public function candidates(User $user, string $rawLabel, array $catalog, ?CourseStore $store, ?string $barcode = null, ?string $chain = null, ?array $index = null, ?float $unitPrice = null, string $unit = CourseProduct::UNIT_PIECE): array
    {
        $found = [];
        $sure = $this->sure($user, $rawLabel, $catalog, $store, $barcode, $chain);
        if ($sure !== null) {
            $found[spl_object_id($sure->article)] = $sure;
        }
        $normalized = CourseStoreAlias::normalize($rawLabel);
        if ($normalized === '') {
            return array_values($found);
        }
        $line = CourseLabelSimilarity::parse($rawLabel);
        $storeId = $store?->getId();
        $chainKey = $this->chainKey($store, $chain);

        // Avec un index, seuls les articles qui partagent une cle avec le libelle sont compares.
        $ranks = null;
        if ($index !== null) {
            $ranks = [];
            foreach (array_keys(self::keys($line, $normalized)) as $key) {
                foreach ($index[$key] ?? [] as $rank) {
                    $ranks[$rank] = true;
                }
            }
            ksort($ranks);
        }
        foreach ($ranks !== null ? array_keys($ranks) : array_keys($catalog) as $rank) {
            $entry = $catalog[$rank];
            $product = $entry['product'];
            $id = spl_object_id($product);
            if (isset($found[$id])) {
                continue;
            }
            $best = null;
            foreach ($entry['texts'] ?? [self::text($entry['normalizedName'], 'name')] as $text) {
                $same = $text['normalized'] === $normalized;
                // Deux tailles connues et differentes: jamais le meme article, inutile de comparer le texte.
                if (CourseLabelSimilarity::sizes($line['measure'], $text['parsed']['measure']) === CourseLabelSimilarity::SIZES_DIFFERENT || (!$same && !CourseLabelSimilarity::near($line, $text['parsed']))) {
                    continue;
                }
                $compared = CourseLabelSimilarity::compare($line, $text['parsed']);
                $score = $same && $compared['sizes'] !== CourseLabelSimilarity::SIZES_DIFFERENT ? 1.0 : $compared['score'];
                if ($score < self::SUGGEST) {
                    continue;
                }
                $proposal = $this->proposal($product, $text, $score, $same, $chainKey, $storeId);
                if ($best === null || self::before($proposal, $best)) {
                    $best = $proposal;
                }
            }
            // Le nom de l'article figure en mots entiers dans le libelle (ou l'inverse): simple proposition.
            $name = $entry['normalizedName'];
            if ($best === null && mb_strlen($name) >= 3 && (self::containsWords($normalized, $name) || self::containsWords($name, $normalized))) {
                $shown = $this->encryption->decrypt($product->getEncryptedName());
                $best = new CourseLineProposal(CourseLineProposal::SOURCE_ARTICLE_NAME, sprintf('le nom de cet article (« %s ») figure dans le libellé', $shown), round(min(0.59, 0.3 + mb_strlen($name) / max(1, mb_strlen($normalized)) * 0.29), 3), CourseLineProposal::TRUST_SUGGEST, $product);
            }
            if ($best !== null) {
                $found[$id] = $best;
            }
        }

        // Un libelle que plusieurs articles se partagent (la bouteille et le pack d'une meme eau): aucun n'est sur. Le
        // prix de la ligne designe l'un d'eux quand il les departage nettement (« à vérifier »); sinon rien n'est
        // preselectionne.
        $claimants = $sure === null ? $this->claimants($user, $normalized, $catalog, $store, $chainKey) : [];
        if (count($claimants) > 1) {
            $lasts = [];
            foreach ($claimants as $id => $claimant) {
                $lasts[$id] = $claimant['last'][$unit] ?? null;
            }
            $picked = $unitPrice !== null ? self::separatedByPrice($unitPrice, $lasts) : null;
            $euros = static fn (float $amount): string => FrenchNumber::money($amount);
            foreach ($found as $id => $one) {
                if ($one->trust === CourseLineProposal::TRUST_CHECK) {
                    $found[$id] = $one->with(CourseLineProposal::TRUST_SUGGEST);
                }
            }
            foreach ($claimants as $id => $claimant) {
                $found[$id] = match (true) {
                    $picked === $id => new CourseLineProposal(CourseLineProposal::SOURCE_SHOP_LABEL, sprintf('%d articles portent ce libellé dans cette enseigne ; le prix de la ligne (%s) correspond au dernier prix de celui-ci (%s)', count($claimants), $euros((float) $unitPrice), $euros((float) $lasts[$id])), 0.97, CourseLineProposal::TRUST_CHECK, $claimant['product']),
                    $picked !== null => new CourseLineProposal(CourseLineProposal::SOURCE_SHOP_LABEL, sprintf('même libellé dans cette enseigne, mais son dernier prix (%s) ne correspond pas au prix de la ligne (%s)', $euros((float) $lasts[$id]), $euros((float) $unitPrice)), 0.9, CourseLineProposal::TRUST_SUGGEST, $claimant['product']),
                    default => new CourseLineProposal(CourseLineProposal::SOURCE_SHOP_LABEL, sprintf('%d articles portent ce libellé dans cette enseigne, et le prix de la ligne ne les départage pas : à vous de choisir', count($claimants)), 0.95, CourseLineProposal::TRUST_SUGGEST, $claimant['product']),
                };
            }
            $found = array_values($found);
            usort($found, static fn (CourseLineProposal $a, CourseLineProposal $b): int => self::before($a, $b) ? -1 : (self::before($b, $a) ? 1 : 0));

            return array_slice($found, 0, self::KEPT);
        }

        $found = array_values($found);
        usort($found, static fn (CourseLineProposal $a, CourseLineProposal $b): int => self::before($a, $b) ? -1 : (self::before($b, $a) ? 1 : 0));
        // Deux articles « à vérifier » a egalite: aucun n'est preselectionne, les deux sont proposes.
        $checks = array_values(array_filter($found, static fn (CourseLineProposal $one): bool => $one->trust === CourseLineProposal::TRUST_CHECK));
        $tie = count($checks) > 1 && $checks[0]->strength - $checks[1]->strength < self::TIE;
        foreach ($found as $index => $one) {
            if ($one->trust === CourseLineProposal::TRUST_CHECK && ($tie || $one !== $checks[0] || $sure !== null)) {
                $found[$index] = $one->with(CourseLineProposal::TRUST_SUGGEST);
            }
        }

        return array_slice($found, 0, self::KEPT);
    }

    /** @param array<string, mixed> $text */
    private function proposal(CourseProduct $product, array $text, float $score, bool $same, string $chainKey, ?int $storeId): CourseLineProposal
    {
        $where = $text['storeName'] !== null && $text['storeName'] !== '' ? ' chez ' . $text['storeName'] : '';
        if ($text['kind'] === 'label') {
            $sameChain = $chainKey !== '' && $text['chain'] === $chainKey;
            if ($same && $sameChain) {
                return new CourseLineProposal(CourseLineProposal::SOURCE_CHAIN_LABEL, $storeId !== null && $text['storeId'] === $storeId ? 'même libellé déjà acheté dans ce magasin' : 'même libellé déjà vu' . $where, 0.96, CourseLineProposal::TRUST_CHECK, $product);
            }
            $reason = $same ? sprintf('même libellé vu%s (autre enseigne)', $where) : sprintf('libellé proche de « %s », vu%s', $text['shown'], $where . ($sameChain ? '' : ' (autre enseigne)'));

            return new CourseLineProposal(CourseLineProposal::SOURCE_SIMILAR_LABEL, $reason, round($sameChain ? $score * 0.95 : $score * 0.9, 3), $sameChain && $score >= self::PRESELECT ? CourseLineProposal::TRUST_CHECK : CourseLineProposal::TRUST_SUGGEST, $product);
        }
        if ($text['kind'] === 'display') {
            return new CourseLineProposal(CourseLineProposal::SOURCE_ARTICLE_NAME, sprintf('le libellé ressemble au type et à la marque de cet article (« %s »)', $text['shown']), round($score * 0.8, 3), CourseLineProposal::TRUST_SUGGEST, $product);
        }
        $reason = sprintf($text['kind'] === 'german' ? 'libellé proche du nom allemand de cet article (« %s »)' : 'libellé proche du nom de cet article (« %s »)', $text['shown']);

        return new CourseLineProposal(CourseLineProposal::SOURCE_ARTICLE_NAME, $reason, round($score * 0.88, 3), $score >= self::PRESELECT_NAME ? CourseLineProposal::TRUST_CHECK : CourseLineProposal::TRUST_SUGGEST, $product);
    }

    /** Vrai quand $a passe avant $b: le plus sur d'abord, puis le plus fort. */
    private static function before(CourseLineProposal $a, CourseLineProposal $b): bool
    {
        $rank = [CourseLineProposal::TRUST_SURE => 0, CourseLineProposal::TRUST_CHECK => 1, CourseLineProposal::TRUST_SUGGEST => 2];

        return [$rank[$a->trust] ?? 3, -$a->strength] < [$rank[$b->trust] ?? 3, -$b->strength];
    }

    /**
     * Correspondance sure seulement: meme code-barres, libelle deja associe a un produit dans ce magasin, ou nom de
     * produit identique au libelle.
     *
     * C'est la seule admise quand un ticket est confirme sans relecture.
     *
     * @param array<int, array{product: CourseProduct, normalizedName: string}> $catalog
     */
    public function matchExact(User $user, string $rawLabel, array $catalog, ?CourseStore $store, ?string $barcode = null, ?string $chain = null): ?CourseProduct
    {
        return $this->sure($user, $rawLabel, $catalog, $store, $barcode, $chain)?->article;
    }

    /**
     * Vrai quand ce libelle designe plusieurs articles a la fois (plusieurs articles achetes sous ce libelle dans
     * l'enseigne, ou plusieurs articles de ce nom): aucun rapprochement n'est sur, et un ticket qui porte une telle
     * ligne n'est pas confirme sans relecture.
     *
     * @param array<int, array{product: CourseProduct, normalizedName: string, texts?: list<array<string, mixed>>}> $catalog
     */
    public function ambiguous(User $user, string $rawLabel, array $catalog, ?CourseStore $store, ?string $chain = null): bool
    {
        $normalized = CourseStoreAlias::normalize($rawLabel);

        return $normalized !== '' && count($this->claimants($user, $normalized, $catalog, $store, $this->chainKey($store, $chain))) > 1;
    }

    /**
     * Les articles qu'un libelle designe a egalite: ceux achetes sous ce libelle dans l'enseigne (libelles lus sur
     * les tickets confirmes), celui que ce magasin lui associe, et ceux qui portent ce nom.
     *
     * @param array<int, array<string, mixed>> $catalog
     *
     * @return array<int, array{product: CourseProduct, last: array<string, float>}> par spl_object_id de l'article
     */
    private function claimants(User $user, string $normalized, array $catalog, ?CourseStore $store, string $chainKey): array
    {
        $alias = $store !== null ? $this->aliasFor($user, $store, $normalized)?->getProduct() : null;
        $claimants = [];
        foreach ($catalog as $entry) {
            $claims = $entry['product'] === $alias || $entry['normalizedName'] === $normalized;
            foreach ($claims ? [] : ($entry['texts'] ?? []) as $text) {
                // Sans enseigne connue, un libelle vu dans n'importe quelle enseigne compte.
                if ($text['kind'] === 'label' && $text['normalized'] === $normalized && ($chainKey === '' || $text['chain'] === $chainKey)) {
                    $claims = true;
                    break;
                }
            }
            if ($claims) {
                $claimants[spl_object_id($entry['product'])] = ['product' => $entry['product'], 'last' => $entry['last'] ?? []];
            }
        }

        return $claimants;
    }

    /**
     * Departage par le prix des articles qui portent le meme libelle (la bouteille et le pack): rend la cle de celui
     * dont le dernier prix correspond au prix de la ligne (a $tolerance pres), quand le prix les departage nettement:
     * lui seul y correspond, et le dernier prix de chacun des autres est connu.
     *
     * Null sinon.
     *
     * @param array<int|string, ?float> $lasts dernier prix de chaque article, null quand il n'est pas connu
     */
    public static function separatedByPrice(float $price, array $lasts, float $tolerance = CourseLineInsight::TOLERANCE): int|string|null
    {
        if ($price <= 0) {
            return null;
        }
        $picked = null;
        foreach ($lasts as $key => $last) {
            if ($last === null || $last <= 0) {
                return null;
            }
            if (abs(log($price / $last)) <= log($tolerance)) {
                if ($picked !== null) {
                    return null;
                }
                $picked = $key;
            }
        }

        return $picked;
    }

    private function chainKey(?CourseStore $store, ?string $chain): string
    {
        return $store !== null ? CourseChains::key(CourseChains::of($store, (string) $this->encryption->decrypt($store->getEncryptedName()))) : CourseChains::key($chain);
    }

    /**
     * Le rapprochement sur d'un libelle, avec sa raison; null quand il n'y en a pas.
     *
     * @param array<int, array{product: CourseProduct, normalizedName: string, texts?: list<array<string, mixed>>}> $catalog
     */
    public function sure(User $user, string $rawLabel, array $catalog, ?CourseStore $store, ?string $barcode, ?string $chain = null): ?CourseLineProposal
    {
        // Le code-barres identifie le produit sans ambiguite, quel que soit le libelle du magasin.
        if ($barcode !== null && $barcode !== '') {
            foreach ($catalog as $entry) {
                // « 0123456789012 » et « 123456789012 » sont le meme code.
                if (CourseBarcodeLookup::same((string) $entry['product']->getBarcode(), $barcode)) {
                    return new CourseLineProposal(CourseLineProposal::SOURCE_BARCODE, 'même code-barres', 1.0, CourseLineProposal::TRUST_SURE, $entry['product']);
                }
            }
        }

        $normalized = CourseStoreAlias::normalize($rawLabel);
        if ($normalized === '') {
            return null;
        }
        // Un libelle que plusieurs articles se partagent n'en designe aucun a coup sur (voir candidates()).
        if (count($this->claimants($user, $normalized, $catalog, $store, $this->chainKey($store, $chain))) > 1) {
            return null;
        }

        if ($store !== null) {
            $alias = $this->aliasFor($user, $store, $normalized);
            if ($alias !== null && $alias->getProduct() !== null && !$alias->getProduct()->isArchived()) {
                return new CourseLineProposal(CourseLineProposal::SOURCE_SHOP_LABEL, 'même libellé déjà associé à cet article dans ce magasin', 1.0, CourseLineProposal::TRUST_SURE, $alias->getProduct());
            }
        }

        // Le libelle est le nom d'un article, et d'un seul: deux articles du meme nom (la bouteille et le pack d'une
        // meme eau) ne sont pas departages automatiquement.
        $named = null;
        foreach ($catalog as $entry) {
            if ($entry['normalizedName'] !== '' && $entry['normalizedName'] === $normalized) {
                if ($named !== null) {
                    return null;
                }
                $named = $entry['product'];
            }
        }

        return $named !== null ? new CourseLineProposal(CourseLineProposal::SOURCE_NAME, 'le libellé est le nom de cet article', 1.0, CourseLineProposal::TRUST_SURE, $named) : null;
    }

    /** @var array<string, array<int, array<string, mixed>>>|null catalogues construits entre prime() et forget(); null hors de cette fenetre */
    private ?array $memo = null;

    /** @var array<int, array<string, CourseProductAlias>> alias d'un magasin lus en une fois (prime()), par identifiant de magasin */
    private array $primed = [];

    /**
     * Lit en une fois tous les alias d'un magasin, pour un ecran qui examine toutes les lignes d'un ticket (sans cela:
     * une requete par ligne).
     *
     * A refermer par forget() une fois les lignes examinees.
     */
    public function prime(User $user, ?CourseStore $store): void
    {
        $this->memo ??= [];
        $id = $store?->getId();
        if ($store === null || $id === null || isset($this->primed[$id])) {
            return;
        }
        $this->primed[$id] = [];
        foreach ($this->aliases->findBy(['user' => $user, 'store' => $store]) as $alias) {
            $this->primed[$id][CourseStoreAlias::normalize($alias->getNormalizedLabel())] = $alias;
        }
    }

    public function forget(): void
    {
        $this->memo = null;
        $this->primed = [];
    }

    /** Alias magasin + libelle, y compris celui appris plus tot dans la meme requete. */
    private function aliasFor(User $user, CourseStore $store, string $normalized): ?CourseProductAlias
    {
        $pending = $this->pending[spl_object_id($store) . '|' . $normalized] ?? null;
        if ($pending !== null && $this->entityManager->contains($pending)) {
            return $pending;
        }
        if ($store->getId() !== null && isset($this->primed[$store->getId()])) {
            return $this->primed[$store->getId()][$normalized] ?? null;
        }

        // Un magasin qui vient d'etre cree n'a encore aucun alias en base.
        return $store->getId() !== null ? $this->aliases->findOneForUserStoreAndLabel($user, $store, $normalized) : null;
    }

    /**
     * Vrai si $needle figure dans $haystack en mots entiers: "lait" est dans "lait demi ecreme", pas dans "laitue" ni
     * dans "chocolait".
     *
     * Evite d'associer un libelle a un produit sur un simple morceau de mot.
     */
    public static function containsWords(string $haystack, string $needle): bool
    {
        return $needle !== '' && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($needle, '/') . '(?![\p{L}\p{N}])/u', $haystack) === 1;
    }

    /**
     * Enregistre/actualise l'alias magasin+libelle -> produit afin qu'un futur ticket du meme magasin
     * portant le meme libelle brut soit auto-associe.
     */
    public function learn(User $user, string $rawLabel, CourseProduct $product, CourseStore $store): void
    {
        $normalized = CourseStoreAlias::normalize($rawLabel);
        if ($normalized === '') {
            return;
        }

        // Le meme libelle peut figurer deux fois sur un ticket: l'alias n'est cree qu'une fois.
        $existing = $this->aliasFor($user, $store, $normalized);
        if ($existing !== null) {
            if ($existing->getProduct() !== $product) {
                $existing->setProduct($product);
            }

            return;
        }

        $alias = (new CourseProductAlias())
            ->setUser($user)
            ->setStore($store)
            ->setProduct($product)
            ->setNormalizedLabel($normalized);

        $this->entityManager->persist($alias);
        $this->pending[spl_object_id($store) . '|' . $normalized] = $alias;
    }
}
