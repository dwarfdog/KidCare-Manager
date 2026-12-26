<?php

namespace App\Form;

use App\Entity\BankGoal;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\GreaterThan;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\NotBlank;

final class BankGoalType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Objectif',
                'empty_data' => '',
                'constraints' => [new NotBlank()],
                'attr' => ['placeholder' => 'Vacances, matelas de sécurité…'],
            ])
            ->add('targetAmount', NumberType::class, [
                'label' => 'Montant cible (€)',
                'scale' => 2,
                // Vide: le message de la contrainte, sans toucher au montant deja porte.
                'setter' => static fn (BankGoal $goal, ?float $value): ?BankGoal => $value !== null ? $goal->setTargetAmount($value) : null,
                'constraints' => [new NotBlank(['message' => 'Indiquez le montant cible.']), new GreaterThan(0)],
            ])
            ->add('linkedAccount', ChoiceType::class, [
                'label' => 'Compte lié (facultatif)',
                'required' => false,
                'placeholder' => '— Aucun —',
                'choices' => $options['account_choices'],
                'help' => 'Si un compte est choisi, la progression suit son solde.',
            ])
            ->add('linkedRule', ChoiceType::class, [
                'label' => 'Récurrence qui alimente l\'objectif (facultatif)',
                'required' => false,
                'placeholder' => '— Aucune —',
                'choices' => $options['rule_choices'],
                'help' => 'Chaque échéance réalisée de cette récurrence fait avancer l\'objectif. Ignorée si un compte est lié.',
            ])
            ->add('currentAmount', NumberType::class, [
                'label' => 'Montant de départ (€)',
                'help' => 'Ce qui était déjà mis de côté avant le suivi. Ignoré si un compte est lié.',
                'scale' => 2,
                'required' => false,
                'empty_data' => '0',
                'constraints' => [new GreaterThanOrEqual(0, message: 'Le montant de départ ne peut pas être négatif.')],
            ])
            ->add('targetDate', DateType::class, [
                'label' => 'Date cible (facultative)',
                'required' => false,
                'widget' => 'single_text',
                'help' => 'Permet de calculer l\'épargne mensuelle nécessaire.',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => BankGoal::class,
            'account_choices' => [],
            'rule_choices' => [],
        ]);
    }
}
