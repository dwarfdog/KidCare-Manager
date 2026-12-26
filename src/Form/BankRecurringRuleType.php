<?php

namespace App\Form;

use App\Entity\BankRecurringRule;
use App\Entity\BankTransaction;
use App\Service\BankChoiceProvider;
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
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\GreaterThan;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final class BankRecurringRuleType extends AbstractType
{
    public const FREQUENCIES = [
        BankRecurringRule::FREQUENCY_MONTHLY => 'Mensuelle',
        BankRecurringRule::FREQUENCY_YEARLY => 'Annuelle',
    ];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        BankCategoryDirection::check($builder, $options['keeps_initial_category']);
        $builder
            ->add('type', ChoiceType::class, [
                'label' => 'Type',
                'choices' => [
                    'Dépense' => BankTransaction::TYPE_EXPENSE,
                    'Revenu' => BankTransaction::TYPE_INCOME,
                ],
            ])
            ->add('label', TextType::class, ['label' => 'Libellé', 'constraints' => [new NotBlank()]])
            ->add('amount', NumberType::class, ['label' => 'Montant', 'scale' => 2, 'constraints' => [new NotBlank(['message' => 'Indiquez le montant.']), new GreaterThan(0)]])
            ->add('account', ChoiceType::class, ['label' => 'Compte', 'choices' => $options['account_choices']])
            ->add('category', ChoiceType::class, ['label' => 'Catégorie', 'choices' => $options['category_choices'], 'required' => false, 'placeholder' => '— Sans catégorie —'])
            ->add('frequency', ChoiceType::class, [
                'label' => 'Fréquence',
                'choices' => array_flip(self::FREQUENCIES),
            ])
            ->add('transferAccount', ChoiceType::class, [
                'label' => 'Virement vers (facultatif)',
                'choices' => $options['account_choices'],
                'required' => false,
                'placeholder' => '— Aucun : dépense ou revenu ordinaire —',
                'help' => 'Pour une épargne régulière : chaque échéance devient un virement vers ce compte au lieu d\'une dépense.',
            ])
            ->add('member', ChoiceType::class, [
                'label' => 'Pour qui',
                'choices' => $options['member_choices'],
                'required' => false,
                'placeholder' => 'Le foyer',
                'help' => 'Les opérations générées seront attribuées à cette personne.',
            ])
            ->add('startDate', DateType::class, [
                'label' => 'Première échéance',
                'widget' => 'single_text',
                'help' => 'Son jour fixe le jour habituel des occurrences suivantes.',
            ])
            ->add('endDate', DateType::class, ['label' => 'Dernière échéance (facultatif)', 'required' => false, 'widget' => 'single_text'])
            ->add('isSalaryReference', CheckboxType::class, [
                'label' => 'Repère de salaire',
                'required' => false,
                'help' => 'Sa prochaine occurrence marque le début de la période suivante (borne du reste à vivre et des prévisions).',
            ])
            ->add('periodAttachment', ChoiceType::class, [
                'label' => 'Rattachement (revenus)',
                'choices' => [
                    'Comptée dans la période où elle tombe' => BankRecurringRule::ATTACHMENT_CURRENT,
                    'Réservée à la période suivante' => BankRecurringRule::ATTACHMENT_NEXT,
                ],
                'help' => 'Pour un revenu qui arrive juste avant le salaire mais sert au budget suivant. Ignoré pour une dépense.',
            ]);

        if ($options['allow_catch_up']) {
            $builder->add('catchUp', CheckboxType::class, [
                'label' => 'Créer aussi les occurrences passées',
                'required' => false,
                'help' => 'Si la première échéance est antérieure à aujourd\'hui : crée les opérations depuis cette date, comme réalisées et à vérifier. Sinon la récurrence démarre à sa prochaine échéance.',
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
            'allow_catch_up' => false,
            'member_choices' => [],
            'constraints' => [new Callback([self::class, 'validateRule'])],
        ]);
    }

    public static function validateRule(mixed $data, ExecutionContextInterface $context): void
    {
        if (!is_array($data)) {
            return;
        }

        $transferAccount = $data['transferAccount'] ?? null;
        if ($transferAccount !== null && $transferAccount === ($data['account'] ?? null)) {
            $context->buildViolation('Le compte de destination doit être différent du compte de la récurrence.')
                ->atPath('[transferAccount]')
                ->addViolation();
        }
        if ($transferAccount !== null && ($data['type'] ?? null) !== BankTransaction::TYPE_EXPENSE) {
            $context->buildViolation('Un virement récurrent part du compte de la récurrence : choisissez le type « Dépense ».')
                ->atPath('[transferAccount]')
                ->addViolation();
        }

        $startDate = $data['startDate'] ?? null;
        $endDate = $data['endDate'] ?? null;
        if ($startDate instanceof \DateTimeInterface && $endDate instanceof \DateTimeInterface && $endDate < $startDate) {
            $context->buildViolation('La dernière échéance doit être postérieure ou égale à la première.')
                ->atPath('[endDate]')
                ->addViolation();
        }
    }
}
