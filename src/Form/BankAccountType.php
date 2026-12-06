<?php

namespace App\Form;

use App\Entity\BankAccount;
use App\Service\BankAccountManager;
use App\Service\BankLoanCalculator;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final class BankAccountType extends AbstractType
{
    /** Debut du pret: deja en cours de remboursement, premiere echeance a venir, ou differe. */
    public const START_STARTED = 'started';
    public const START_LATER = 'later';
    public const START_DEFERRAL = 'deferral';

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
                'help' => 'Montant emprunté, ou capital restant quand vous avez commencé à suivre ce prêt. Pour un prêt qui commence plus tard ou avec un différé, c\'est le capital restant dû au départ ; sinon, il sert seulement à la barre de progression.',
            ])
            ->add('loanReferenceCapital', NumberType::class, [
                'label' => 'Capital restant dû',
                'required' => false,
                'scale' => 2,
                'html5' => true,
                'constraints' => [new GreaterThanOrEqual(0)],
                'help' => 'Montant lu sur votre relevé ou votre tableau d\'amortissement.',
            ])
            ->add('loanReferenceDate', DateType::class, [
                'label' => 'Constaté le',
                'required' => false,
                'widget' => 'single_text',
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
            ->add('loanStart', ChoiceType::class, [
                'label' => 'Début du prêt',
                'expanded' => true,
                'choices' => [
                    'Déjà en cours de remboursement' => self::START_STARTED,
                    'Commence plus tard, sans différé' => self::START_LATER,
                    'Avec un différé (à venir ou en cours)' => self::START_DEFERRAL,
                ],
            ])
            ->add('loanFirstPaymentDate', DateType::class, [
                'label' => 'Première échéance le',
                'required' => false,
                'widget' => 'single_text',
                'help' => 'Aucune échéance avant cette date. Le jour de prélèvement en est déduit.',
            ])
            ->add('loanFundsDate', DateType::class, [
                'label' => 'Fonds versés le',
                'required' => false,
                'widget' => 'single_text',
                'help' => 'Le différé commence au premier jour de prélèvement qui suit cette date.',
            ])
            ->add('loanDeferralMonths', IntegerType::class, [
                'label' => 'Durée du différé (mois)',
                'required' => false,
                'constraints' => [new Range(min: 1, max: 600)],
                'attr' => ['min' => 1, 'max' => 600],
                'help' => 'Un prélèvement de différé par mois ; la première échéance de capital vient le mois suivant.',
            ])
            ->add('loanDeferralInterestPaid', CheckboxType::class, [
                'label' => 'Intérêts payés pendant le différé',
                'required' => false,
                'help' => 'Sinon, les intérêts de chaque mois s\'ajoutent au capital (le taux est alors obligatoire).',
            ])
            ->add('loanDeferralInsurancePaid', CheckboxType::class, [
                'label' => 'Assurance payée pendant le différé',
                'required' => false,
            ])
            ->add('loanDeferralInsuranceToCapital', ChoiceType::class, [
                'label' => 'Assurance non payée pendant le différé',
                'expanded' => true,
                'required' => false,
                'placeholder' => false,
                'choices' => ['Ajoutée au capital' => 'capital', 'Pas due' => 'none'],
                'help' => 'Montant de l\'assurance : « Dont assurance », plus bas.',
            ])
            ->add('loanDeferralPayment', NumberType::class, [
                'label' => 'Prélevé chaque mois pendant le différé',
                'required' => false,
                'scale' => 2,
                'html5' => true,
                'constraints' => [new GreaterThanOrEqual(0)],
                'help' => 'Intérêts et/ou assurance, comme sur votre offre de prêt. Compte dans vos mensualités pendant le différé.',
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
            // Pret dont le capital a pu grossir pendant un differe (interets ou assurance ajoutes au capital):
            // son capital restant du peut alors depasser le capital de depart.
            'loan_capitalizes' => false,
        ]);
        $resolver->setNormalizer('constraints', static fn (Options $options): array => [
            new Callback(static fn (mixed $data, ExecutionContextInterface $context) => self::validateAccount($data, $context, (bool) $options['loan_capitalizes'])),
        ]);
    }

    public static function validateAccount(mixed $data, ExecutionContextInterface $context, bool $capitalizes = false): void
    {
        if (!is_array($data) || ($data['type'] ?? null) !== BankAccount::TYPE_LOAN) {
            return;
        }

        $start = (string) ($data['loanStart'] ?? self::START_STARTED);
        $today = new \DateTimeImmutable('today');
        if ($start === self::START_LATER || $start === self::START_DEFERRAL) {
            if (($data['loanInitialCapital'] ?? null) === null || (float) $data['loanInitialCapital'] <= 0.0) {
                $context->buildViolation('Indiquez le montant emprunté : c\'est le capital restant dû au départ.')
                    ->atPath('[loanInitialCapital]')
                    ->addViolation();
            }
        }
        if ($start === self::START_LATER) {
            $first = $data['loanFirstPaymentDate'] ?? null;
            if (!$first instanceof \DateTimeInterface) {
                $context->buildViolation('Indiquez la date de la première échéance.')
                    ->atPath('[loanFirstPaymentDate]')
                    ->addViolation();
            } elseif (\DateTimeImmutable::createFromInterface($first)->setTime(0, 0) <= $today) {
                $context->buildViolation('La première échéance doit être dans le futur. Pour un prêt déjà commencé, choisissez « Déjà en cours de remboursement ».')
                    ->atPath('[loanFirstPaymentDate]')
                    ->addViolation();
            }

            return;
        }
        if ($start === self::START_DEFERRAL) {
            $funds = $data['loanFundsDate'] ?? null;
            $months = $data['loanDeferralMonths'] ?? null;
            $day = $data['loanPaymentDay'] ?? null;
            if (!$funds instanceof \DateTimeInterface) {
                $context->buildViolation('Indiquez la date de versement des fonds.')->atPath('[loanFundsDate]')->addViolation();
            }
            if ($months === null || (int) $months < 1) {
                $context->buildViolation('Indiquez la durée du différé, en mois.')->atPath('[loanDeferralMonths]')->addViolation();
            }
            if ($day === null) {
                $context->buildViolation('Indiquez le jour de prélèvement : il fixe les dates du différé.')->atPath('[loanPaymentDay]')->addViolation();
            }
            if ($funds instanceof \DateTimeInterface && $months !== null && (int) $months >= 1 && $day !== null) {
                $probe = (new BankAccount())->setLoanPaymentDay((int) $day)->setLoanFundsDate($funds)->setLoanDeferralMonths((int) $months);
                $first = BankLoanCalculator::firstCapitalDate($probe);
                if ($first !== null && $first <= $today) {
                    $context->buildViolation(sprintf('Avec ces dates, la première échéance de capital (le %s) est déjà passée : choisissez « Déjà en cours de remboursement ».', $first->format('d/m/Y')))
                        ->atPath('[loanDeferralMonths]')
                        ->addViolation();
                }
            }
            if (empty($data['loanDeferralInterestPaid']) && ($data['loanAnnualRate'] ?? null) === null) {
                $context->buildViolation('Les intérêts non payés pendant le différé s\'ajoutent au capital : indiquez le taux annuel (0 pour un prêt sans intérêts).')
                    ->atPath('[loanAnnualRate]')
                    ->addViolation();
            }
            if ((!empty($data['loanDeferralInterestPaid']) || !empty($data['loanDeferralInsurancePaid'])) && (($data['loanDeferralPayment'] ?? null) === null || (float) $data['loanDeferralPayment'] <= 0.0)) {
                $context->buildViolation('Indiquez le montant prélevé chaque mois pendant le différé.')
                    ->atPath('[loanDeferralPayment]')
                    ->addViolation();
            }
            if (empty($data['loanDeferralInsurancePaid']) && !in_array($data['loanDeferralInsuranceToCapital'] ?? null, ['capital', 'none'], true)) {
                $context->buildViolation('Indiquez ce que devient l\'assurance non payée pendant le différé.')
                    ->atPath('[loanDeferralInsuranceToCapital]')
                    ->addViolation();
            }

            return;
        }

        $referenceDate = $data['loanReferenceDate'] ?? null;
        if ($referenceDate instanceof \DateTimeInterface && \DateTimeImmutable::createFromInterface($referenceDate)->setTime(0, 0) > $today) {
            $context->buildViolation('La date du constat ne peut pas être dans le futur.')
                ->atPath('[loanReferenceDate]')
                ->addViolation();
        }

        if (($data['loanReferenceCapital'] ?? null) === null && ($data['loanInitialCapital'] ?? null) === null) {
            $context->buildViolation('Indiquez le capital restant dû du prêt (ou, pour un prêt qui démarre, le capital de départ).')
                ->atPath('[loanReferenceCapital]')
                ->addViolation();
        }

        $initial = $data['loanInitialCapital'] ?? null;
        $reference = $data['loanReferenceCapital'] ?? null;
        if (!$capitalizes && $initial !== null && $reference !== null && (float) $reference > (float) $initial + 0.005) {
            $context->buildViolation('Le capital restant dû ne peut pas dépasser le capital de départ.')
                ->atPath('[loanReferenceCapital]')
                ->addViolation();
        }
    }
}
