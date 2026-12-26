<?php

namespace App\Service\Course\Offline;

use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseSubcategoryRepository;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseCardSettings;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseNumbers;
use App\Service\Course\CourseProductCategoryFollower;
use App\Service\Course\CourseProductEditor;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\CourseUnits;
use App\Service\FrenchNumber;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\FormInterface;

/**
 * Les reglages d'un article et d'une fiche du catalogue vus par le rejeu des actions faites sans reseau: leur valeur
 * actuelle, leur comparaison (la valeur vue par l'appareil avant son changement, la valeur du serveur, la valeur
 * demandee), leur ecriture lisible pour l'ecran « Conflits », et leur enregistrement, qui passe par le formulaire et
 * les services de l'ecran en ligne (CourseProductEditor, CourseCardSettings).
 *
 * Un « reglage » peut tenir sur plusieurs champs du formulaire qui n'ont de sens qu'ensemble: la famille et sa
 * sous-categorie, le contenu du paquet (nombre × contenu + unite), l'unite de comparaison et son nom.
 */
final class CourseOfflineFields
{
    /** Reglages d'un article => champs du formulaire (App\Form\CourseProductType). */
    public const PRODUCT = [
        'name' => ['name'],
        'usualName' => ['usualName'],
        'brand' => ['brand'],
        'precision' => ['precision'],
        'family' => ['category', 'subcategory'],
        'defaultUnit' => ['defaultUnit'],
        'content' => ['unitCount', 'unitQuantity', 'contentUnit'],
        'deposit' => ['deposit'],
        'barcode' => ['barcode'],
        'germanName' => ['germanName'],
    ];

    /** Reglages d'une fiche (type de produit, ou article sans type) => champs de CourseCardSettings. */
    public const TYPE = [
        'name' => ['name'],
        'family' => ['category', 'subcategory'],
        'compare' => ['compareUnit', 'compareLabel'],
    ];

    public const LABELS = [
        'name' => 'Nom',
        'usualName' => 'Type de produit',
        'brand' => 'Marque',
        'precision' => 'Précision',
        'family' => 'Famille et sous-catégorie',
        'defaultUnit' => 'Vendu',
        'content' => 'Contenu du paquet',
        'deposit' => 'Consigne',
        'barcode' => 'Code-barres',
        'germanName' => 'Nom en allemand',
        'compare' => 'Unité de comparaison des prix',
    ];

    private const NUMBERS = ['unitCount', 'unitQuantity', 'deposit'];
    private const EMPTY = '(vide)';

    public function __construct(
        private readonly CourseProductEditor $editor,
        private readonly CourseProductManager $productManager,
        private readonly CourseProductOrganizer $organizer,
        private readonly CourseArticles $articles,
        private readonly CourseCardSettings $cardSettings,
        private readonly CourseCatalog $catalog,
        private readonly CourseCategoryRepository $categories,
        private readonly CourseSubcategoryRepository $subcategories,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @return array<string, string> ce que porte un article, par champ du formulaire */
    public function productValues(CourseProduct $product): array
    {
        $content = CourseProductManager::contentFields($product);

        return [
            'name' => $this->productManager->name($product),
            'usualName' => (string) $this->organizer->usualName($product),
            'brand' => (string) $this->organizer->brand($product),
            'precision' => (string) $this->articles->precision($product),
            'category' => (string) $product->getCategory()?->getPublicId(),
            'subcategory' => (string) $product->getSubcategory()?->getPublicId(),
            'defaultUnit' => $product->getDefaultUnit(),
            'unitCount' => self::number($content['count']),
            'unitQuantity' => self::number($content['each']),
            'contentUnit' => (string) $content['unit'],
            'deposit' => self::number($product->getDepositAmount()),
            'barcode' => (string) $product->getBarcode(),
            'germanName' => (string) $this->productManager->germanName($product),
        ];
    }

    /**
     * @return array<string, string>|null ce que porte une fiche (cle « g... » ou « p... »), ou null si elle n'existe
     *                                    plus; « label »: son nom a l'ecran (celui de l'article quand elle n'a pas de type)
     */
    public function typeValues(User $user, string $key): ?array
    {
        $this->catalog->reset();
        $entry = preg_match('/^[gp][0-9A-HJKMNP-TV-Z]{26}$/', $key) === 1 ? $this->catalog->entry($user, $key) : null;
        if ($entry === null) {
            return null;
        }
        /** @var list<CourseProduct> $members */
        $members = array_map(static fn (array $article): CourseProduct => $article['product'], $entry['articles']);
        [$category, $sub] = CourseProductOrganizer::majority($members);
        /** @var CourseProductGroup|null $group */
        $group = $entry['group'];
        $first = $members[0] ?? null;

        return [
            // Une fiche sans type montre un nom de type vide (templates/courses/_card.html.twig): c'est la valeur de
            // base que l'appareil envoie. Le nom de l'article ne sert qu'a designer la fiche (label).
            'name' => $entry['named'] ? (string) $entry['name'] : '',
            'label' => (string) $entry['name'],
            'category' => (string) $category?->getPublicId(),
            'subcategory' => (string) $sub?->getPublicId(),
            'compareUnit' => (string) ($group !== null ? $group->getCompareUnit() : $first?->getCompareUnit()),
            'compareLabel' => (string) ($group !== null ? $group->getCompareLabel() : $first?->getCompareLabel()),
        ];
    }

    /** Nom d'un article pour l'ecran « Conflits ». */
    public function productLabel(CourseProduct $product): string
    {
        $type = $this->organizer->usualName($product);
        $label = $this->articles->label($product);

        return $type !== null && $type !== '' && !str_contains($label, $type) ? $type . ' · ' . $label : $label;
    }

    /**
     * Les reglages touches par des champs.
     *
     * @param array<string, list<string>> $map    PRODUCT ou TYPE
     * @param array<string, mixed>        $fields
     * @return list<string>
     */
    public static function touched(array $map, array $fields): array
    {
        $touched = [];
        foreach ($map as $setting => $names) {
            if (array_intersect($names, array_keys($fields)) !== []) {
                $touched[] = $setting;
            }
        }

        return $touched;
    }

    /**
     * Vrai quand deux ecritures d'un reglage ont la meme valeur.
     *
     * Un champ absent d'un cote vaut le champ vide.
     *
     * @param list<string>         $names champs du reglage
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    public static function same(array $names, array $a, array $b): bool
    {
        // Sans contenu saisi, l'unite du contenu n'est pas une valeur: le formulaire en preselectionne toujours une
        // (« g » ou « ml », templates/courses/_content_fields.html.twig) alors que l'article n'en porte aucune.
        $unit = static fn (array $side): mixed => in_array('unitQuantity', $names, true) && self::normal('unitQuantity', $side['unitQuantity'] ?? '') === '' ? '' : ($side['contentUnit'] ?? '');
        foreach ($names as $name) {
            [$left, $right] = $name === 'contentUnit' ? [$unit($a), $unit($b)] : [$a[$name] ?? '', $b[$name] ?? ''];
            if (self::normal($name, $left) !== self::normal($name, $right)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Les champs d'un reglage, pris dans $from puis completes par $fallback.
     *
     * @param list<string>         $names
     * @param array<string, mixed> $from
     * @param array<string, mixed> $fallback
     * @return array<string, string>
     */
    public static function pick(array $names, array $from, array $fallback = []): array
    {
        $picked = [];
        foreach ($names as $name) {
            $value = array_key_exists($name, $from) ? $from[$name] : ($fallback[$name] ?? '');
            $picked[$name] = is_scalar($value) ? trim((string) $value) : '';
        }

        return $picked;
    }

    /**
     * Un reglage ecrit pour etre lu sur l'ecran « Conflits ».
     *
     * @param array<string, mixed> $values champs du reglage
     */
    public function text(User $user, string $setting, array $values): string
    {
        $value = static fn (string $name): string => is_scalar($values[$name] ?? null) ? trim((string) $values[$name]) : '';
        if ($setting === 'family') {
            $category = $value('category') !== '' ? $this->categories->findOneForUserByPublicId($user, $value('category')) : null;
            $sub = $value('subcategory') !== '' ? $this->subcategories->findOneForUserByPublicId($user, $value('subcategory')) : null;
            if ($category === null) {
                return $sub !== null ? 'Sous-catégorie « ' . $sub->getName() . ' »' : 'Aucune famille';
            }

            return $category->getName() . ' › ' . ($sub !== null ? $sub->getName() : 'sans sous-catégorie');
        }
        if ($setting === 'content') {
            $count = CourseNumbers::tryParse($value('unitCount'));
            $each = CourseNumbers::tryParse($value('unitQuantity'));
            $parts = [];
            if ($count !== null && $count > 0 && ($each === null || abs($count - 1.0) > 0.0005)) {
                $parts[] = self::french($count) . ($each !== null ? ' ×' : ($count >= 2 ? ' unités' : ' unité'));
            }
            if ($each !== null && $each > 0) {
                $parts[] = self::french($each) . ($value('contentUnit') !== '' ? ' ' . $value('contentUnit') : ' (unité non dite)');
            }

            return $parts !== [] ? implode(' ', $parts) : self::EMPTY;
        }
        if ($setting === 'deposit') {
            $amount = CourseNumbers::tryParse($value('deposit'));

            return $amount === null ? self::EMPTY : ($amount < 0.005 ? 'pas de consigne' : FrenchNumber::money($amount));
        }
        if ($setting === 'defaultUnit') {
            return [
                CourseProduct::UNIT_PIECE => 'À la pièce',
                CourseProduct::UNIT_KG => 'Au poids (prix au kilo)',
                CourseProduct::UNIT_L => 'Au volume (prix au litre)',
                CourseProduct::UNIT_G => 'Au poids (prix au gramme)',
                CourseProduct::UNIT_ML => 'Au volume (prix au millilitre)',
            ][$value('defaultUnit')] ?? self::EMPTY;
        }
        if ($setting === 'compare') {
            $label = $value('compareLabel');

            return match ($value('compareUnit')) {
                CourseProductGroup::COMPARE_KG => 'Au kilo',
                CourseProductGroup::COMPARE_L => 'Au litre',
                CourseProductGroup::COMPARE_UNIT, CourseProductGroup::COMPARE_PIECE => 'À l\'unité' . (CourseUnits::isNamedUnit($label) ? ' (' . $label . ')' : ''),
                default => 'Pas encore réglée',
            };
        }
        $names = self::PRODUCT[$setting] ?? self::TYPE[$setting] ?? [$setting];
        $text = $value($names[0]);

        return $text !== '' ? $text : self::EMPTY;
    }

    /**
     * Cree un article a partir des champs du formulaire, avec les regles de l'ecran « Nouvel article ».
     *
     * @param array<string, mixed> $fields
     * @return CourseProduct|string l'article cree, ou ce que le formulaire refuse
     */
    public function createProduct(User $user, array $fields): CourseProduct|string
    {
        $form = $this->editor->newForm($user, [], true, ['csrf_protection' => false]);
        $form->submit($this->forForm($form, self::pick(array_keys(iterator_to_array($form)), $fields, ['defaultUnit' => CourseProduct::UNIT_PIECE])));
        if (!$form->isValid()) {
            return self::errors($form);
        }
        $product = $this->editor->create($user, $form);
        $this->entityManager->flush();
        $this->catalog->reset();

        return $product;
    }

    /**
     * Enregistre des champs sur un article, avec les regles de l'ecran « Modifier le produit »: les champs absents
     * gardent ce que l'article porte.
     *
     * @param array<string, mixed> $fields
     * @param list<string>         $notices recoit ce qui est reste tel quel dans la Banque (CourseProductCategoryFollower::unfollowed())
     * @return string|null ce que le formulaire refuse, ou null quand c'est enregistre
     */
    public function applyProduct(User $user, CourseProduct $product, array $fields, array &$notices = []): ?string
    {
        $previousCategory = $product->getCategory();
        $hadType = $this->editor->hasType($product);
        $family = array_intersect(['category', 'subcategory'], array_keys($fields)) !== [];
        if ($family && $hadType) {
            // Rien ne serait enregistre: l'appelant recoit un refus au lieu d'un succes.
            return 'Cet article a maintenant un type de produit : sa famille est celle du type, elle se règle sur la fiche du type.';
        }
        // Une famille que l'action ne touche pas n'est pas resoumise: archivee depuis, le formulaire la refuserait
        // (elle n'est plus dans ses choix) alors que l'action ne la modifie pas.
        $form = $this->editor->editForm($user, $product, ['csrf_protection' => false], $family ? null : false);
        $form->submit($this->forForm($form, self::pick(array_keys(iterator_to_array($form)), $fields, $this->productValues($product))));
        if (!$form->isValid()) {
            return self::errors($form);
        }
        $notices = array_column(CourseProductCategoryFollower::unfollowed($this->editor->update($user, $product, $form, $previousCategory, $hadType)), 'text');
        $this->catalog->reset();

        return null;
    }

    /**
     * Enregistre des reglages sur une fiche, avec les regles de la fiche en ligne.
     *
     * @param array<string, mixed> $fields
     * @return array{found: bool, error: ?string, key: ?string}
     */
    public function applyType(User $user, string $key, array $fields): array
    {
        $this->catalog->reset();
        $result = $this->cardSettings->apply($user, $key, $fields);
        $this->catalog->reset();

        return $result;
    }

    /**
     * Les valeurs telles que le formulaire les attend: les nombres dans l'ecriture du pays.
     *
     * @param array<string, string> $values
     * @return array<string, string>
     */
    private function forForm(FormInterface $form, array $values): array
    {
        $separator = (new \NumberFormatter(\Locale::getDefault(), \NumberFormatter::DECIMAL))->getSymbol(\NumberFormatter::DECIMAL_SEPARATOR_SYMBOL);
        foreach (self::NUMBERS as $name) {
            if ($form->has($name) && ($values[$name] ?? '') !== '') {
                $number = CourseNumbers::tryParse($values[$name]);
                if ($number !== null) {
                    $values[$name] = str_replace('.', $separator, self::number($number));
                }
            }
        }

        return $values;
    }

    private static function errors(FormInterface $form): string
    {
        $messages = [];
        foreach ($form->getErrors(true) as $error) {
            $origin = $error->getOrigin();
            $label = $origin !== null && !$origin->isRoot() ? (string) ($origin->getConfig()->getOption('label') ?: $origin->getName()) : '';
            $messages[] = ($label !== '' ? $label . ' : ' : '') . $error->getMessage();
        }

        return $messages !== [] ? implode(' ', array_unique($messages)) : 'La saisie n\'a pas été acceptée.';
    }

    private static function normal(string $name, mixed $value): string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';
        if (in_array($name, self::NUMBERS, true)) {
            return self::number(CourseNumbers::tryParse($text));
        }
        if ($name === 'barcode') {
            return preg_replace('/\D+/', '', $text) ?? '';
        }
        if ($name === 'usualName') {
            return CourseProductOrganizer::cleanName($text);
        }
        if ($name === 'compareUnit') {
            return $text === CourseProductGroup::COMPARE_PIECE ? CourseProductGroup::COMPARE_UNIT : $text;
        }

        return preg_replace('/\s+/u', ' ', $text) ?? $text;
    }

    /** Un nombre sans zeros inutiles, au millieme; chaine vide pour « rien ». */
    private static function number(?float $value): string
    {
        if ($value === null) {
            return '';
        }
        $text = rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');

        return $text === '' || $text === '-0' ? '0' : $text;
    }

    private static function french(float $value): string
    {
        return str_replace('.', ',', self::number($value));
    }
}
