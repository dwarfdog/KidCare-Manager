<?php

namespace App\Form;

use App\Entity\CourseProduct;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\GreaterThan;
use Symfony\Component\Validator\Constraints\Length;

final class CourseShoppingListItemType extends AbstractType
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
            ->add('product', ChoiceType::class, [
                'label' => 'Produit du catalogue',
                'required' => false,
                'placeholder' => 'Aucun : article libre',
                'choices' => $options['product_choices'],
            ])
            ->add('label', TextType::class, [
                'label' => 'ou article libre',
                'required' => false,
                'attr' => ['placeholder' => 'Par exemple : piles, cadeau…', 'maxlength' => 120],
                'constraints' => [new Length(['max' => 120])],
            ])
            ->add('desiredQuantity', NumberType::class, [
                'label' => 'Quantité souhaitée',
                'scale' => 3,
                'html5' => true,
                'attr' => ['min' => '0.001', 'step' => '0.001'],
                'constraints' => [new GreaterThan(0)],
            ])
            ->add('unit', ChoiceType::class, [
                'label' => 'Unité',
                'choices' => self::UNIT_LABELS,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null, 'product_choices' => []]);
    }
}
