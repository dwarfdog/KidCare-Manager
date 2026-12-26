<?php

namespace App\Form;

use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseSubcategory;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseBarcodeLookup;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\LessThan;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Formulaire d'un article du catalogue. Chaque reglage n'a qu'un endroit:
 *  - ici, ce qui est propre a l'article: son libelle, son type de produit, sa marque, sa precision, comment il
 *    se vend, ce que contient son paquet, sa consigne, son code-barres;
 *  - sur la fiche de son type: la famille, la sous-categorie et l'unite de comparaison des prix, qui valent
 *    pour tous les articles du type. Un article sans type garde ici sa famille et sa sous-categorie.
 */
final class CourseProductType extends AbstractType
{
    /** « Vendu »: trois choix. Les valeurs g et ml deja enregistrees restent proposees a l'article qui les porte. */
    private const UNIT_LABELS = [
        'À la pièce (paquet, boîte, bouteille)' => CourseProduct::UNIT_PIECE,
        'Au poids (prix au kilo)' => CourseProduct::UNIT_KG,
        'Au volume (prix au litre)' => CourseProduct::UNIT_L,
    ];

    private const LEGACY_UNIT_LABELS = [
        CourseProduct::UNIT_G => 'Au poids (prix au gramme)',
        CourseProduct::UNIT_ML => 'Au volume (prix au millilitre)',
    ];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $units = self::UNIT_LABELS;
        if (isset(self::LEGACY_UNIT_LABELS[$options['current_unit']])) {
            $units[self::LEGACY_UNIT_LABELS[$options['current_unit']]] = $options['current_unit'];
        }
        $builder
            ->add('name', TextType::class, [
                'label' => 'Nom de l\'article (libellé du ticket)',
                'constraints' => [new NotBlank(['message' => 'Le nom de l\'article est obligatoire.'])],
            ])
            ->add('usualName', TextType::class, [
                'label' => 'Type de produit',
                'required' => false,
                'help' => 'Le type auquel appartient cet article, large, sans marque ni contenu : « Mimolette », « Œufs », « Yaourts aux fruits ». Les articles d\'un même type sont comparés entre eux et d\'une enseigne à l\'autre. La famille, la sous-catégorie et l\'unité de comparaison des prix se règlent sur la fiche du type, pour tous ses articles. Vide : l\'article reste sans type.',
                'attr' => ['list' => 'course-type-names', 'autocomplete' => 'off'],
                'constraints' => [new Length(['max' => 120])],
            ])
            ->add('brand', TextType::class, [
                'label' => 'Marque',
                'required' => false,
                'constraints' => [new Length(['max' => 80])],
            ])
            ->add('precision', TextType::class, [
                'label' => 'Précision',
                'required' => false,
                'help' => 'Ce qui distingue cet article dans son type : « râpé », « demi-sel », « extra-vieille, en bloc », « fraise ».',
                'attr' => ['maxlength' => CourseArticles::PRECISION_LENGTH],
                'constraints' => [new Length(['max' => CourseArticles::PRECISION_LENGTH])],
            ]);
        if ($options['with_family']) {
            $builder
                ->add('category', ChoiceType::class, [
                    'label' => 'Famille',
                    'placeholder' => 'Aucune',
                    'required' => false,
                    'choices' => $options['category_choices'],
                    'choice_value' => static fn (?CourseCategory $category): string => $category?->getPublicId() ?? '',
                    'attr' => ['data-course-family-target' => 'family', 'data-action' => 'course-family#filter'],
                ])
                ->add('subcategory', ChoiceType::class, [
                    'label' => 'Sous-catégorie',
                    'placeholder' => 'À ranger',
                    'required' => false,
                    'choices' => $options['subcategory_choices'],
                    'choice_value' => static fn (?CourseSubcategory $sub): string => $sub?->getPublicId() ?? '',
                    'choice_label' => static fn (?CourseSubcategory $sub): string => (string) $sub?->getName(),
                    'choice_attr' => static fn (?CourseSubcategory $sub): array => ['data-family' => (string) $sub?->getCategory()?->getPublicId()],
                    'help' => 'Les sous-catégories de la famille choisie.',
                    'attr' => ['data-course-family-target' => 'sub'],
                ]);
        }
        $builder
            ->add('defaultUnit', ChoiceType::class, [
                'label' => 'Vendu',
                'choices' => $units,
                'help' => 'À la pièce : le prix affiché est celui du paquet, même si son contenu est un poids (un paquet de 500 g). Au poids ou au volume : le prix affiché est au kilo ou au litre (fruits, viande à la coupe). « Ajouter à ma liste » et le relevé de prix proposent toujours la pièce pour un article au contenu connu. Ce réglage ne règle pas la comparaison des prix : celle-ci se règle sur la fiche du type.',
            ])
            ->add('unitCount', NumberType::class, [
                'label' => 'Nombre d\'unités dans le paquet',
                'required' => false,
                'constraints' => [new GreaterThanOrEqual(0.0005, message: 'Cette valeur doit être supérieure à 0.')],
            ])
            ->add('unitQuantity', NumberType::class, [
                'label' => 'Contenu d\'une unité',
                'required' => false,
                'constraints' => [new GreaterThanOrEqual(0.0005, message: 'Cette valeur doit être supérieure à 0.')],
            ])
            ->add('contentUnit', ChoiceType::class, [
                'label' => 'Unité du contenu',
                'required' => false,
                'placeholder' => '—',
                'choices' => ['g' => CourseProduct::UNIT_G, 'kg' => CourseProduct::UNIT_KG, 'ml' => CourseProduct::UNIT_ML, 'l' => CourseProduct::UNIT_L],
            ])
            ->add('deposit', NumberType::class, [
                'label' => 'Consigne (€)',
                'required' => false,
                'constraints' => [new GreaterThanOrEqual(0, message: 'La consigne ne peut pas être négative : indiquez 0 s\'il n\'y en a pas.'), new LessThan(1000)],
            ])
            ->add('barcode', TextType::class, [
                'label' => 'Code-barres',
                'required' => false,
                'help' => 'Les chiffres sous le code-barres de l\'emballage (8, 12, 13 ou 14 chiffres). Sert à lire les prix publics et le nom allemand.',
                'constraints' => [
                    new Regex(['pattern' => '/^\\s*\\d{8,14}\\s*$/', 'message' => 'Un code-barres compte de 8 à 14 chiffres.']),
                    // Meme regle que le lecteur de code-barres: le dernier chiffre est une cle de controle. Le code
                    // que la fiche porte deja (lu sur un ticket, par exemple) n'est pas remis en cause.
                    new Callback(static function (mixed $value, ExecutionContextInterface $context) use ($options): void {
                        $code = preg_replace('/\D/', '', (string) $value) ?? '';
                        if (preg_match('/^\d{8,14}$/', $code) === 1 && $code !== (string) $options['known_barcode'] && !CourseBarcodeLookup::valid($code)) {
                            $context->addViolation('Ce code-barres n\'est pas valide : vérifiez les chiffres recopiés.');
                        }
                    }),
                ],
            ])
            ->add('germanName', TextType::class, [
                'label' => 'Nom en allemand',
                'required' => false,
                'help' => 'Pour retrouver l\'article dans un magasin allemand. Peut aussi être lu dans Open Food Facts à partir du code-barres.',
                'constraints' => [new Length(['max' => 160])],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        // known_barcode: le code que la fiche porte deja, pour ne valider que celui qui vient d'etre saisi.
        // with_family: faux quand l'article a un type de produit (sa famille est alors celle du type).
        // current_unit: la valeur « Vendu » deja enregistree, pour garder proposes le gramme et le millilitre.
        $resolver->setDefaults([
            'data_class' => null,
            'category_choices' => [],
            'subcategory_choices' => [],
            'with_family' => true,
            'known_barcode' => null,
            'current_unit' => null,
            'constraints' => [new Callback([self::class, 'validateContent'])],
        ]);
    }

    /**
     * Un contenu sans unite est refuse: le prix au kilo ou au litre ne se calcule pas, et Claude ne complete pas un
     * contenu saisi manuellement. L'inverse reste permis: vider le contenu suffit a le retirer.
     */
    public static function validateContent(mixed $data, ExecutionContextInterface $context): void
    {
        if (!is_array($data)) {
            return;
        }
        $unit = $data['contentUnit'] ?? null;
        if (($data['unitQuantity'] ?? null) !== null && ($unit === null || $unit === '')) {
            $context->buildViolation('Choisissez l\'unité du contenu (g, kg, ml ou l), ou videz le contenu.')->atPath('[contentUnit]')->addViolation();
        }
    }
}
