<?php

namespace App\Form;

use App\Entity\CourseProduct;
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
        'Au centilitre/millilitre (ml)' => CourseProduct::UNIT_ML,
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
                'help' => 'Le nom courant, sans marque, avec la contenance (« Lait demi-écrémé 1 L »). Les produits qui portent le même nom usuel sont regroupés et comparés entre enseignes. Vide : le produit reste hors groupe.',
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
                'label' => 'Unité de référence',
                'choices' => self::UNIT_LABELS,
                'help' => 'Unité dans laquelle le prix de ce produit est suivi et comparé.',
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
        $resolver->setDefaults(['data_class' => null, 'category_choices' => [], 'known_barcode' => null]);
    }
}
