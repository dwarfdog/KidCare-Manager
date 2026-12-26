<?php

namespace App\Tests\Support;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseProductAlias;
use App\Entity\CourseProductGroup;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\CourseStoreAlias;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Un catalogue invente et un long ticket a relire, pour la relecture: libelles deja vus dans le magasin, dans un autre
 * magasin de la meme enseigne, variantes de lecture optique (« GT YORRE » pour « ST YORRE »), libelles allemands
 * inconnus, bouteille seule et pack du meme produit.
 *
 * Partage par CourseReceiptReviewPickerTest et par la suite de bout en bout (tests/Fixtures/prepare_review_e2e.php).
 */
final class ReceiptReviewFixture
{
    /** @var array<string, CourseStore> */
    public array $stores = [];

    /** @var array<string, CourseProduct> */
    public array $articles = [];

    /** @var array<string, CourseProductGroup> */
    public array $types = [];

    /** @var array<string, array<string, true>> libelles deja appris, par magasin */
    private array $learned = [];

    public CourseReceipt $pending;

    public CourseReceipt $confirmed;

    public BankAccount $account;

    private CourseCategory $grocery;

    private CourseCategory $drinks;

    public function __construct(private readonly EntityManagerInterface $manager, private readonly BankEncryptionService $encryption, CourseCategorySeeder $seeder, private readonly User $user)
    {
        // Les familles de Courses se rattachent a cette categorie de la Banque: sans elle, aucune n'est creee.
        $manager->persist((new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE));
        $this->account = (new BankAccount())->setUser($user)->setEncryptedName('Compte relecture')->setType(BankAccount::TYPE_CURRENT);
        $manager->persist($this->account);
        $manager->flush();
        $seeder->ensureForUser($user);
        $manager->flush();
        $this->grocery = $this->category('Épicerie salée');
        $this->drinks = $this->category('Boissons');
        foreach (['kehl' => ['Kaufland Kehl', 'Kaufland', 'DE'], 'rastatt' => ['Kaufland Rastatt', 'Kaufland', 'DE'], 'auchan' => ['Auchan Exempleville', 'Auchan', 'FR']] as $key => [$name, $chain, $country]) {
            $this->stores[$key] = (new CourseStore())->setUser($user)->setEncryptedName($this->secret($name))->setChain($chain)->setCountry($country)->setUsual(true);
            $manager->persist($this->stores[$key]);
        }

        $water = $this->type('Eau gazeuse', 'l');
        $almond = $this->type('Amandes en poudre', 'kg');
        $pasta = $this->type('Coquillettes', 'kg');
        // Bouteille seule et pack du meme produit: deux articles du meme type, de la meme marque.
        $this->articles['bottle'] = $this->article('ST YORRE EAU GAZEU..', $this->drinks, $water, 'Saint-Yorre', 'bouteille', 1, 1.15, 'l');
        $this->articles['pack'] = $this->article('ST YORRE 6X1,15L', $this->drinks, $water, 'Saint-Yorre', 'pack', 6, 1.15, 'l');
        // Variante de lecture optique du libelle de la bouteille: un doublon, sans type ni marque.
        $this->articles['twin'] = $this->article('GT YORRE EAU GAZEU..', $this->drinks);
        // Son nom n'est pas le libelle de Kaufland (sinon le nom identique suffirait a le reconnaitre a coup sur).
        $this->articles['almond'] = $this->article('Amandes en poudre 200 g', $this->grocery, $almond, 'K-Classic', null, null, 200, 'g')->setEncryptedGermanName($this->secret('Mandeln gemahlen'));
        $this->articles['pasta'] = $this->article('COQUILLETTES 500G', $this->grocery, $pasta, 'Combino', null, null, 500, 'g');
        $this->articles['known'] = $this->article('KLC.Tomaten passiert', $this->grocery, $this->type('Purée de tomates', 'kg'), 'K-Classic', null, null, 500, 'g');

        $day = static fn (int $days): \DateTime => new \DateTime('-' . $days . ' days');
        $this->receipt('rastatt', $day(20), [['ST YORRE EAU GAZEU..', 'bottle', 0.54], ['KLC.Mandeln gemahl', 'almond', 1.79]]);
        $this->receipt('rastatt', $day(35), [['GT YORRE EAU GAZEU..', 'twin', 0.52]]);
        $this->receipt('auchan', $day(12), [['ST YORRE 6X1,15L', 'pack', 3.19], ['COQUILLETTES 500G', 'pasta', 0.89]]);
        $this->confirmed = $this->receipt('kehl', $day(40), [['KLC.Tomaten passiert', 'known', 0.69], ['ST YORRE EAU GAZEU..', 'bottle', 0.55]]);
        $manager->flush();
    }

    /**
     * Assez d'articles pour un catalogue de la taille du vrai (plus de 500), et un ticket a relire de
     * $lines lignes dans un magasin Kaufland: les premieres lignes portent les cas a examiner, les
     * suivantes des libelles deja vus dans ce magasin.
     */
    public function fill(int $articles = 520, int $lines = 60): void
    {
        $nouns = ['YAOURT', 'FROMAGE', 'JAMBON', 'BEURRE', 'FARINE', 'SUCRE', 'CAFE', 'THE', 'RIZ', 'LENTILLES', 'HARICOTS', 'CAROTTES', 'POMMES', 'ORANGES', 'BISCUITS', 'CHOCOLAT', 'CONFITURE', 'MIEL', 'HUILE', 'VINAIGRE', 'MOUTARDE', 'LESSIVE', 'SAVON', 'SHAMPOING', 'DENTIFRICE', 'MOUCHOIRS'];
        $kinds = ['NATURE', 'BIO', 'FAMILIAL', 'EXTRA', 'CLASSIQUE'];
        $sizes = [[250, 'g', '250G'], [500, 'g', '500G'], [1, 'kg', '1KG'], [750, 'g', '750G']];
        $brands = ['K-Classic', 'Combino', 'Milbona', 'Belbake', 'Présage', 'Torref', 'Ferme Test', 'Maison Test'];
        $history = [];
        $made = 0;
        foreach ($nouns as $n => $noun) {
            foreach ($kinds as $k => $kind) {
                $type = $this->type(mb_convert_case($noun, MB_CASE_TITLE) . ' ' . mb_strtolower($kind), 'kg');
                foreach ($sizes as $s => [$quantity, $unit, $text]) {
                    if ($made >= $articles) {
                        break 3;
                    }
                    $label = sprintf('%s %s %s', $noun, $kind, $text);
                    $key = 'filler' . $made;
                    $this->articles[$key] = $this->article($label, $this->grocery, $type, $brands[($n + $k + $s) % count($brands)], null, null, $quantity, $unit);
                    $history[] = [$label, $key, round(0.8 + (($n * 7 + $k * 3 + $s) % 40) / 10, 2)];
                    ++$made;
                }
            }
        }
        // Chaque article a deja ete achete dans ce magasin: son libelle y est connu.
        foreach (array_chunk($history, 40) as $index => $chunk) {
            $this->receipt('kehl', new \DateTime('-' . (60 + $index) . ' days'), $chunk);
        }

        $scenario = [
            // Libelle deja associe dans ce magasin: rapprochement sur.
            ['KLC.Tomaten passiert', 0.69],
            // Meme libelle vu dans un autre magasin de l'enseigne: preselectionne, a verifier.
            ['KLC.Mandeln gemahl', 1.79],
            // Prix d'un pack sous le libelle de la bouteille: a signaler.
            ['ST YORRE EAU GAZEU..', 3.24],
            // Libelle allemand inconnu: aucun rapprochement.
            ['Bio Dinkel Vollkornbrot', 2.49],
            // Libelle proche d'un libelle vu ailleurs (autre enseigne): proposition seulement.
            ['COQUILLETTE 500G', 0.95],
        ];
        $receipt = (new CourseReceipt())->setUser($this->user)->setStore($this->stores['kehl'])->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)
            ->setPurchaseDate(new \DateTime('-2 days'))->setEncryptedStoreNameGuess($this->secret('Kaufland Kehl'))->setStoreChainGuess('Kaufland')->setStoreCountryGuess('DE');
        $total = 0.0;
        foreach ($scenario as [$label, $price]) {
            $receipt->addLine($this->line($label, null, $price));
            $total += $price;
        }
        for ($index = 0; count($receipt->getLines()) < $lines && $index < count($history); ++$index) {
            [$label, $key, $price] = $history[$index * 7 % count($history)];
            $receipt->addLine($this->line($label, $this->articles[$key], $price));
            $total += $price;
        }
        $receipt->setTotalAmount(round($total, 2))->setDetectedTotal(round($total, 2));
        $this->manager->persist($receipt);
        $this->pending = $receipt;
        $this->manager->flush();
    }

    /**
     * Rapproche les lignes du ticket a relire comme le fait l'import d'un ticket
     * (App\Service\Course\CourseReceiptImportService): l'article sur, sinon le seul « à vérifier »; une simple
     * proposition ne preselectionne rien.
     */
    public function matchLikeImport(\App\Service\Course\CourseProductMatcher $matcher): void
    {
        $catalog = $matcher->buildCatalog($this->user);
        foreach ($this->pending->getLines() as $line) {
            if ($line->getProduct() === null) {
                $line->setProduct($matcher->match($this->user, (string) $this->encryption->decrypt($line->getEncryptedRawLabel()), $catalog, $this->pending->getStore(), null, $this->pending->getStoreChainGuess(), $line->getUnitPrice(), $line->getUnit()));
            }
        }
        $this->manager->flush();
    }

    private function secret(string $text): string
    {
        return (string) $this->encryption->encrypt($text);
    }

    public function category(string $name): CourseCategory
    {
        return Readable::one($this->manager->getRepository(CourseCategory::class), 'name', $name, ['user' => $this->user]) ?? throw new \LogicException('Famille absente: ' . $name);
    }

    public function type(string $name, string $unit, ?string $label = null): CourseProductGroup
    {
        if (isset($this->types[$name])) {
            return $this->types[$name];
        }
        $group = (new CourseProductGroup())->setUser($this->user)->setEncryptedName($this->secret($name))->setCompare($unit, $label);
        $this->manager->persist($group);

        return $this->types[$name] = $group;
    }

    public function article(string $name, CourseCategory $category, ?CourseProductGroup $type = null, ?string $brand = null, ?string $precision = null, ?float $count = null, ?float $each = null, ?string $unit = null): CourseProduct
    {
        $product = (new CourseProduct())->setUser($this->user)->setEncryptedName($this->secret($name))->setCategory($category)->setDefaultUnit(CourseProduct::UNIT_PIECE)->setGroup($type)
            ->setEncryptedBrand($brand !== null ? $this->secret($brand) : null)->setEncryptedPrecision($precision !== null ? $this->secret($precision) : null)
            ->setUnitCount($count)->setPackageQuantity($each !== null ? $each * ($count ?? 1) : null)->setContentUnit($each !== null ? $unit : null);
        $this->manager->persist($product);

        return $product;
    }

    /**
     * Un ticket confirme, avec le libelle de chaque ligne appris pour ce magasin.
     *
     * @param list<array{0: string, 1: string, 2: float}> $lines libelle, article, prix
     */
    public function receipt(string $store, \DateTime $date, array $lines): CourseReceipt
    {
        $receipt = (new CourseReceipt())->setUser($this->user)->setStore($this->stores[$store])->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate($date)->setTotalAmount(array_sum(array_column($lines, 2)));
        foreach ($lines as [$label, $key, $price]) {
            $receipt->addLine($this->line($label, $this->articles[$key], $price));
            $normalized = CourseStoreAlias::normalize($label);
            if (!isset($this->learned[$store][$normalized])) {
                $this->learned[$store][$normalized] = true;
                $this->manager->persist((new CourseProductAlias())->setUser($this->user)->setStore($this->stores[$store])->setProduct($this->articles[$key])->setNormalizedLabel($normalized));
            }
        }
        $receipt->markConfirmed();
        $this->manager->persist($receipt);

        return $receipt;
    }

    private function line(string $label, ?CourseProduct $product, float $price): CourseReceiptLine
    {
        return (new CourseReceiptLine())->setUser($this->user)->setEncryptedRawLabel($this->secret($label))->setProduct($product)->setCategory($product?->getCategory() ?? $this->grocery)
            ->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice($price)->setLineTotal($price)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH);
    }
}
