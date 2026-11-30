<?php

namespace App\Form;

use App\Entity\BankAccount;
use App\Service\BankAccountManager;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\LessThanOrEqual;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final class BankAccountType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Nom',
                'constraints' => [new NotBlank(['message' => 'Le nom est obligatoire.'])],
            ])
            ->add('type', ChoiceType::class, [
                'label' => 'Type',
                'choices' => array_flip(BankAccountManager::TYPES),
            ])
            ->add('initialBalance', NumberType::class, [
                'label' => 'Solde initial',
                'required' => false,
                'scale' => 2,
                'html5' => true,
                'help' => 'Solde du compte à la date ci-contre, avant les opérations saisies dans l\'application.',
            ])
            ->add('initialBalanceDate', DateType::class, [
                'label' => 'Date du solde initial',
                'required' => false,
                'widget' => 'single_text',
            ])
            ->add('iban', TextType::class, [
                'label' => 'IBAN',
                'required' => false,
            ])
            ->add('loanInitialCapital', NumberType::class, [
                'label' => 'Capital de départ',
                'required' => false,
                'scale' => 2,
                'html5' => true,
                'constraints' => [new GreaterThanOrEqual(0)],
                'help' => 'Montant emprunté, ou capital restant quand tu as commencé à suivre ce prêt. Sert uniquement à la barre de progression.',
            ])
            ->add('loanReferenceCapital', NumberType::class, [
                'label' => 'Capital restant dû',
                'required' => false,
                'scale' => 2,
                'html5' => true,
                'constraints' => [new GreaterThanOrEqual(0)],
                'help' => 'Montant lu sur ton relevé ou ton tableau d\'amortissement.',
            ])
            ->add('loanReferenceDate', DateType::class, [
                'label' => 'Constaté le',
                'required' => false,
                'widget' => 'single_text',
                'constraints' => [new LessThanOrEqual('today', message: 'La date du constat ne peut pas être dans le futur.')],
                'help' => 'Les échéances réalisées après cette date sont déduites automatiquement.',
            ])
            ->add('loanMonthlyPayment', NumberType::class, [
                'label' => 'Mensualité',
                'required' => false,
                'scale' => 2,
                'html5' => true,
                'constraints' => [new GreaterThanOrEqual(0)],
                'help' => 'Montant prélevé chaque mois, assurance comprise.',
            ])
            ->add('loanPaymentDay', IntegerType::class, [
                'label' => 'Jour de prélèvement',
                'required' => false,
                'constraints' => [new Range(min: 1, max: 31)],
                'attr' => ['min' => 1, 'max' => 31],
                'help' => 'Jour du mois, de 1 à 31.',
            ])
            ->add('loanDebitAccount', ChoiceType::class, [
                'label' => 'Compte débité',
                'required' => false,
                'placeholder' => '— Choisir un compte courant —',
                'choices' => $options['debit_account_choices'],
                'help' => 'Chaque mensualité est enregistrée comme une dépense de ce compte.',
            ])
            ->add('loanCategory', ChoiceType::class, [
                'label' => 'Catégorie des échéances',
                'required' => false,
                'placeholder' => '— Sans catégorie —',
                'choices' => $options['loan_category_choices'],
                'help' => 'Appliquée à toutes les échéances du prêt, passées et futures.',
            ])
            ->add('loanAnnualRate', NumberType::class, [
                'label' => 'Taux annuel (%)',
                'required' => false,
                'scale' => 3,
                'html5' => true,
                'constraints' => [new Range(min: 0, max: 30)],
                'help' => 'Facultatif. Avec un taux, chaque échéance paie d\'abord les intérêts du mois et seul le reste diminue le capital. Sans taux, la mensualité entière est déduite.',
            ])
            ->add('loanEndDate', DateType::class, [
                'label' => 'Date de fin',
                'required' => false,
                'widget' => 'single_text',
                'help' => 'Facultative. Si elle est saisie, elle fait foi ; sinon elle est calculée.',
            ])
            ->add('loanInsuranceMonthly', NumberType::class, [
                'label' => 'Dont assurance',
                'required' => false,
                'scale' => 2,
                'html5' => true,
                'constraints' => [new GreaterThanOrEqual(0)],
                'help' => 'Facultatif. Part de la mensualité qui paie l\'assurance : elle ne rembourse pas le capital.',
            ])
            ->add('ownerMember', ChoiceType::class, [
                'label' => 'À qui est-ce ?',
                'required' => false,
                'placeholder' => 'Le foyer',
                'choices' => $options['member_choices'],
            ])
            ->add('defaultMember', ChoiceType::class, [
                'label' => 'Opérations attribuées par défaut à',
                'required' => false,
                'placeholder' => 'Le foyer',
                'choices' => $options['member_choices'],
                'help' => 'Proposé à chaque nouvelle opération de ce compte ; modifiable opération par opération.',
            ])
            ->add('lowBalanceThreshold', NumberType::class, [
                'label' => 'Seuil de solde bas',
                'required' => false,
                'scale' => 2,
                'html5' => true,
                'help' => 'Facultatif. Le tableau de bord prévient quand le solde prévu passe sous ce montant dans les 30 jours.',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => null,
            'debit_account_choices' => [],
            'loan_category_choices' => [],
            'member_choices' => [],
            'constraints' => [new Callback([self::class, 'validateAccount'])],
        ]);
    }

    public static function validateAccount(mixed $data, ExecutionContextInterface $context): void
    {
        if (!is_array($data) || ($data['type'] ?? null) !== BankAccount::TYPE_LOAN) {
            return;
        }

        if (($data['loanReferenceCapital'] ?? null) === null && ($data['loanInitialCapital'] ?? null) === null) {
            $context->buildViolation('Indique le capital restant dû du prêt (ou, pour un prêt qui démarre, le capital de départ).')
                ->atPath('[loanReferenceCapital]')
                ->addViolation();
        }

        $initial = $data['loanInitialCapital'] ?? null;
        $reference = $data['loanReferenceCapital'] ?? null;
        if ($initial !== null && $reference !== null && (float) $reference > (float) $initial + 0.005) {
            $context->buildViolation('Le capital restant dû ne peut pas dépasser le capital de départ.')
                ->atPath('[loanReferenceCapital]')
                ->addViolation();
        }
    }
}
