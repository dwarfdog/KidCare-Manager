<?php

namespace App\Form;

use App\Entity\CourseCategory;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\ColorType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;

final class CourseCategoryType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Nom',
                'empty_data' => '',
                'constraints' => [new NotBlank()],
            ])
            ->add('parentCategory', ChoiceType::class, [
                'label' => 'Catégorie de la Banque',
                'help' => 'Catégorie de la Banque dans laquelle cette famille est comptée, pour les budgets et les analyses.',
                'choices' => $options['bank_category_choices'],
                'placeholder' => 'Choisissez…',
                'constraints' => [new NotBlank(['message' => 'Choisissez une catégorie de la Banque.'])],
            ])
            ->add('color', ColorType::class, [
                'label' => 'Couleur',
                'empty_data' => '',
                'constraints' => [new NotBlank(['message' => 'Choisissez une couleur.'])],
            ])
            ->add('icon', TextType::class, [
                'label' => 'Icône',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => CourseCategory::class, 'bank_category_choices' => []]);
    }
}
