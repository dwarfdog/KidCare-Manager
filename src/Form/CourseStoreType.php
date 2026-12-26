<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

final class CourseStoreType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Nom du magasin',
                'constraints' => [
                    new NotBlank(['message' => 'Le nom du magasin est obligatoire.']),
                    new Length(['max' => 120, 'maxMessage' => 'Le nom du magasin est trop long : {{ limit }} caractères au plus.']),
                ],
            ])
            ->add('chain', TextType::class, [
                'label' => 'Enseigne',
                'required' => false,
                'constraints' => [new Length(['max' => 120, 'maxMessage' => 'Le nom de l\'enseigne est trop long : {{ limit }} caractères au plus.'])],
                'help' => 'Sert à regrouper les magasins d\'une même enseigne (exemple : Carrefour).',
            ])
            ->add('address', TextType::class, [
                'label' => 'Adresse',
                'required' => false,
            ])
            ->add('country', ChoiceType::class, [
                'label' => 'Pays',
                'choices' => ['France' => 'FR', 'Allemagne' => 'DE', 'Belgique' => 'BE', 'Luxembourg' => 'LU', 'Suisse' => 'CH', 'Espagne' => 'ES', 'Italie' => 'IT'],
            ])
            ->add('usual', CheckboxType::class, [
                'label' => 'Magasin d\'habitude',
                'required' => false,
                'help' => 'Seuls les magasins d\'habitude entrent dans le calcul des listes de courses.',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null]);
    }
}
