<?php

namespace App\Form;

use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\ColorType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;

final class BankCategoryType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Nom',
                'empty_data' => '',
                'constraints' => [new NotBlank()],
            ])
            ->add('type', ChoiceType::class, [
                'label' => 'Type',
                // Vide: le message de la contrainte, sans toucher au type deja porte.
                'setter' => static fn (BankCategory $category, ?string $value): ?BankCategory => $value !== null ? $category->setType($value) : null,
                'constraints' => [new NotBlank(['message' => 'Choisissez un type.'])],
                'choices' => [
                    'Dépense' => BankCategory::TYPE_EXPENSE,
                    'Revenu' => BankCategory::TYPE_INCOME,
                    'Neutre' => BankCategory::TYPE_NEUTRAL,
                    'Virement' => BankCategory::TYPE_TRANSFER,
                ],
            ])
            ->add('budgetFamily', ChoiceType::class, [
                'label' => 'Famille (besoins / envies / épargne)',
                'required' => false,
                'placeholder' => '— Non classée —',
                'choices' => array_flip(BankCategory::FAMILIES),
                'help' => 'Sert à la répartition 50/30/20 des dépenses. Sans effet pour un revenu ou un virement.',
            ])
            ->add('incomeNature', ChoiceType::class, [
                'label' => 'Nature d\'une entrée d\'argent dans cette catégorie',
                'required' => false,
                'placeholder' => 'Automatique',
                'choices' => array_flip(BankTransaction::NATURES),
                'help' => 'Automatique : un revenu pour une catégorie de revenus, un remboursement pour une catégorie de dépenses. Seuls les « revenus » comptent dans les revenus des analyses.',
            ])
            ->add('color', ColorType::class, [
                'label' => 'Couleur',
                'empty_data' => '',
                'constraints' => [new NotBlank(['message' => 'Choisissez une couleur.'])],
            ])
            ->add('icon', TextType::class, [
                'label' => 'Icône',
                'required' => false,
                'empty_data' => 'tag',
                'help' => 'Nom d\'une icône Font Awesome, par exemple « car » ou « house ».',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => BankCategory::class]);
    }
}
