<?php

namespace App\Form;

use App\Entity\BankBudget;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\GreaterThan;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final class BankBudgetType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('category', ChoiceType::class, [
                'label' => 'Catégorie',
                'choices' => $options['category_choices'],
                'help' => 'Les dépenses réalisées de cette catégorie sont comparées au plafond.',
            ])
            ->add('periodType', ChoiceType::class, [
                'label' => 'Période',
                // Vide (ici et plus bas): le message de la contrainte, sans toucher a la valeur deja portee.
                'setter' => static fn (BankBudget $budget, ?string $value): ?BankBudget => $value !== null ? $budget->setPeriodType($value) : null,
                'constraints' => [new NotBlank(['message' => 'Choisissez une période.'])],
                'choices' => [
                    'Mensuelle (reconduite chaque mois)' => BankBudget::PERIOD_MONTH,
                    'Hebdomadaire (reconduite chaque semaine)' => BankBudget::PERIOD_WEEK,
                    'Annuelle (reconduite chaque annee)' => BankBudget::PERIOD_YEAR,
                    'Personnalisee (dates fixes, sans reconduction)' => BankBudget::PERIOD_CUSTOM,
                ],
            ])
            ->add('periodStart', DateType::class, [
                'label' => 'Début',
                'widget' => 'single_text',
                'setter' => static fn (BankBudget $budget, ?\DateTimeInterface $value): ?BankBudget => $value !== null ? $budget->setPeriodStart($value) : null,
                'constraints' => [new NotBlank(['message' => 'Indiquez la date de début.'])],
            ])
            ->add('periodEnd', DateType::class, [
                'label' => 'Fin',
                'widget' => 'single_text',
                'setter' => static fn (BankBudget $budget, ?\DateTimeInterface $value): ?BankBudget => $value !== null ? $budget->setPeriodEnd($value) : null,
                'constraints' => [new NotBlank(['message' => 'Indiquez la date de fin.'])],
            ])
            ->add('amount', NumberType::class, [
                'label' => 'Plafond de dépenses (€)',
                'scale' => 2,
                'setter' => static fn (BankBudget $budget, ?float $value): ?BankBudget => $value !== null ? $budget->setAmount($value) : null,
                'constraints' => [new NotBlank(['message' => 'Indiquez le plafond.']), new GreaterThan(0)],
                'help' => 'Montant maximum à ne pas dépasser sur la période.',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => BankBudget::class,
            'category_choices' => [],
            'constraints' => [new Callback([self::class, 'validateBudgetPeriod'])],
        ]);
    }

    public static function validateBudgetPeriod(mixed $data, ExecutionContextInterface $context): void
    {
        if (!$data instanceof BankBudget) {
            return;
        }

        if ($data->getPeriodEnd() < $data->getPeriodStart()) {
            $context->buildViolation('La date de fin doit etre posterieure ou egale a la date de debut.')
                ->atPath('periodEnd')
                ->addViolation();
        }
    }
}
