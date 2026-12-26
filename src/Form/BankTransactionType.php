<?php

namespace App\Form;

use App\Entity\BankAccount;
use App\Entity\BankAnticipatedCharge;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Service\BankChoiceProvider;
use App\Service\BankTransactionManager;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\GreaterThan;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final class BankTransactionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        BankCategoryDirection::check($builder, $options['keeps_initial_category']);
        $typeChoices = BankTransactionManager::TYPES;
        if (!$options['allow_internal_transfer']) {
            unset($typeChoices[BankTransactionManager::TYPE_INTERNAL_TRANSFER]);
        }

        $builder
            ->add('account', ChoiceType::class, [
                'label' => 'Compte',
                'choices' => $options['account_choices'],
                'choice_attr' => static fn (BankAccount $account): array => ['data-public-id' => $account->getPublicId()],
            ])
            ->add('targetAccount', ChoiceType::class, [
                'label' => 'Vers le compte',
                'choices' => $options['account_choices'],
                'placeholder' => '— Choisir —',
                'required' => false,
            ])
            ->add('category', ChoiceType::class, [
                'label' => 'Catégorie',
                'placeholder' => '— Sans catégorie —',
                'choices' => $options['category_choices'],
                'choice_attr' => static fn (BankCategory $category): array => ['data-public-id' => $category->getPublicId()],
                'required' => false,
            ])
            ->add('type', ChoiceType::class, [
                'label' => 'Type',
                'choices' => array_flip($typeChoices),
            ])
            ->add('date', DateType::class, [
                'label' => 'Date',
                'widget' => 'single_text',
            ])
            ->add('label', TextType::class, [
                'label' => 'Libellé',
                'constraints' => [new NotBlank()],
            ])
            ->add('amount', NumberType::class, [
                'label' => 'Montant',
                'scale' => 2,
                'constraints' => [new NotBlank(['message' => 'Indiquez le montant.']), new GreaterThan(0)],
            ])
            ->add('status', ChoiceType::class, [
                'label' => 'Statut',
                'choices' => array_flip(BankTransactionManager::STATUSES),
            ])
            ->add('nature', ChoiceType::class, [
                'label' => 'Nature de l\'entrée',
                'required' => false,
                'placeholder' => 'D\'après la catégorie',
                'choices' => array_flip(BankTransaction::NATURES),
                'help' => 'Seul un « revenu » compte dans vos revenus. Un remboursement diminue les dépenses de sa catégorie.',
            ])
            ->add('memberToken', ChoiceType::class, [
                'label' => 'Pour qui',
                'required' => false,
                'placeholder' => 'D\'après le compte',
                'choices' => $options['member_choices'],
            ])
            ->add('isExceptional', CheckboxType::class, [
                'label' => 'Opération exceptionnelle',
                'required' => false,
                'help' => 'Elle reste affichée partout, mais ne compte pas dans les moyennes ni dans les comparaisons.',
            ]);

        // Charge anticipee: seulement quand l'utilisateur en a (ou que l'operation y est deja rattachee).
        if ($options['anticipated_choices'] !== []) {
            $builder->add('anticipatedCharge', ChoiceType::class, [
                'label' => 'Charge anticipée',
                'choices' => $options['anticipated_choices'],
                'choice_attr' => static fn (BankAnticipatedCharge $charge): array => ['data-public-id' => $charge->getPublicId()],
                'placeholder' => '— Aucune —',
                'required' => false,
                'help' => 'Rattachée, la dépense remplace la réservation de la charge pour sa période de paie.',
            ]);
        }
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        $view->vars['category_groups'] = BankChoiceProvider::categoryGroupsByDirection();
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => null,
            'account_choices' => [],
            'category_choices' => [],
            'keeps_initial_category' => false,
            'allow_internal_transfer' => false,
            'member_choices' => [],
            'anticipated_choices' => [],
            'constraints' => [new Callback([self::class, 'validateOperation'])],
        ]);
    }

    public static function validateOperation(mixed $data, ExecutionContextInterface $context): void
    {
        if (!is_array($data) || ($data['type'] ?? null) !== BankTransactionManager::TYPE_INTERNAL_TRANSFER) {
            return;
        }

        $source = $data['account'] ?? null;
        $target = $data['targetAccount'] ?? null;
        if (!$target instanceof BankAccount) {
            $context->buildViolation('Le compte destination est obligatoire pour un virement interne.')
                ->atPath('[targetAccount]')
                ->addViolation();

            return;
        }

        if ($source instanceof BankAccount && $source->getPublicId() === $target->getPublicId()) {
            $context->buildViolation('Les comptes source et destination doivent être différents.')
                ->atPath('[targetAccount]')
                ->addViolation();
        }
    }
}
