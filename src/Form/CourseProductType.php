<?php

namespace App\Form;

use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Service\Course\CourseProductManager;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use App\Service\Course\CourseBarcodeLookup;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\GreaterThan;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Constraints\NotBlank;

final class CourseProductType extends AbstractType
{
    private const UNIT_LABELS = [
        'À la pièce' => CourseProduct::UNIT_PIECE,
        'Au kilo (kg)' => CourseProduct::UNIT_KG,
        'Au gramme (g)' => CourseProduct::UNIT_G,
        'Au litre (l)' => CourseProduct::UNIT_L,
        'Au millilitre (ml)' => CourseProduct::UNIT_ML,
    ];

    private const COMPARE_LABELS = [
        'À la pièce' => CourseProduct::UNIT_PIECE,
        'Au kilo (kg)' => CourseProduct::UNIT_KG,
        'Au gramme (g)' => CourseProduct::UNIT_G,
        'Au litre (l)' => CourseProduct::UNIT_L,
        'Au millilitre (ml)' => CourseProduct::UNIT_ML,
    ];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Nom du produit (libellé du ticket)',
                'constraints' => [new NotBlank(['message' => 'Le nom du produit est obligatoire.'])],
            ])
            ->add('usualName', TextType::class, [
                'label' => 'Nom usuel',
                'required' => false,
                'help' => 'Le nom courant, sans marque ni contenance (« Lait demi-écrémé ») : les formats se comparent au kilo, au litre ou à la pièce. Les produits qui portent le même nom usuel sont regroupés et comparés entre enseignes. Vide : le produit reste hors groupe.',
                'constraints' => [new Length(['max' => 120])],
            ])
            ->add('brand', TextType::class, [
                'label' => 'Marque',
                'required' => false,
                'constraints' => [new Length(['max' => 80])],
            ])
            ->add('category', ChoiceType::class, [
                'label' => 'Catégorie',
                'placeholder' => 'Aucune',
                'required' => false,
                'choices' => $options['category_choices'],
            ])
            ->add('defaultUnit', ChoiceType::class, [
                'label' => 'Vendu',
                'choices' => self::UNIT_LABELS,
                'help' => 'Comment cet article se vend. Cette unité est proposée par « Ajouter à ma liste » et pour un prix relevé en rayon. Elle ne règle pas la comparaison des prix : c\'est le champ suivant.',
            ])
            ->add('compareUnit', ChoiceType::class, [
                'label' => 'Unité de comparaison',
                'mapped' => false,
                'required' => true,
                'choices' => $this->compareChoices($options['compare_state']),
                'data' => $options['compare_state']['shown'],
                'help' => $options['compare_state']['help'],
                // Avertissement si la contenance n'est pas de la meme famille (course_unit_family_controller.js).
                'attr' => ['data-course-unit-family-target' => 'compare', 'data-action' => 'course-unit-family#check', 'data-keep-unit' => (string) ($options['compare_state']['unit'] ?? '')],
            ])
            ->add('packageQuantity', NumberType::class, [
                'label' => 'Contenance d\'une pièce',
                'required' => false,
                'scale' => 3,
                'html5' => true,
                'help' => 'Exemple : 500 pour un pot de 500 g. Avec l\'unité ci-dessous, elle sert à ramener le prix au kilo ou au litre.',
                'constraints' => [new GreaterThan(0)],
            ])
            ->add('contentUnit', ChoiceType::class, [
                'label' => 'Unité de la contenance',
                'required' => false,
                'placeholder' => 'Non renseignée',
                'attr' => ['data-course-unit-family-target' => 'content', 'data-action' => 'course-unit-family#check'],
                'choices' => ['grammes (g)' => CourseProduct::UNIT_G, 'kilos (kg)' => CourseProduct::UNIT_KG, 'millilitres (ml)' => CourseProduct::UNIT_ML, 'litres (l)' => CourseProduct::UNIT_L, 'pièces dans le lot' => CourseProduct::UNIT_PIECE],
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
                'help' => 'Pour retrouver le produit dans un magasin allemand. Peut aussi être lu dans Open Food Facts à partir du code-barres.',
                'constraints' => [new Length(['max' => 160])],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        // known_barcode: le code que la fiche porte deja, pour ne valider que celui qui vient d'etre saisi.
        // compare_state: ce que montre le champ « Unite de comparaison » (voir CourseProductManager::comparisonState()).
        $resolver->setDefaults([
            'data_class' => null,
            'category_choices' => [],
            'known_barcode' => null,
            'compare_state' => ['shown' => CourseProductManager::COMPARE_KEEP, 'group' => false, 'unit' => null, 'label' => null, 'help' => 'Gardée sur cet article ; elle passera à son nom usuel quand il en aura un.'],
            'constraints' => [new Callback([self::class, 'validateContent'])],
        ]);
    }

    /**
     * Une contenance sans unite ne sert a rien: le prix au kilo ou au litre ne se calcule pas, et Claude ne la complete
     * pas puisqu'elle vient de l'utilisateur. L'inverse reste permis: vider la contenance suffit a la retirer.
     */
    public static function validateContent(mixed $data, ExecutionContextInterface $context): void
    {
        if (!is_array($data)) {
            return;
        }
        $unit = $data['contentUnit'] ?? null;
        if (($data['packageQuantity'] ?? null) !== null && ($unit === null || $unit === '')) {
            $context->buildViolation('Choisissez l\'unité de la contenance (g, kg, ml, l ou pièces), ou videz la contenance.')->atPath('[contentUnit]')->addViolation();
        }
    }

    /**
     * Les cinq unites, plus un sixieme choix (celui qui est affiche) quand le reglage actuel n'en fait pas partie:
     * automatique, ou unite comptee choisie sur la fiche du nom usuel.
     *
     * @param array{shown: string, group: bool, unit: ?string, label: ?string, help: string} $state
     *
     * @return array<string, string>
     */
    private function compareChoices(array $state): array
    {
        $choices = self::COMPARE_LABELS;
        if ($state['shown'] === CourseProductManager::COMPARE_KEEP) {
            if (!$state['group']) {
                $label = 'Automatique';
            } elseif ($state['unit'] === CourseProductGroup::COMPARE_UNIT) {
                $label = 'Réglée sur la fiche : à l\'unité comptée' . ($state['label'] !== null && $state['label'] !== '' ? ' (' . $state['label'] . ')' : '');
            } else {
                $label = 'Réglée sur la fiche : automatique';
            }
            $choices[$label] = CourseProductManager::COMPARE_KEEP;
        }

        return $choices;
    }
}
