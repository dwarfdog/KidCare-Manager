<?php

namespace App\Form;

use App\Entity\BankAnticipatedCharge;
use App\Service\BankAnticipatedChargeReader;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\GreaterThan;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/** Charge anticipee: depense attendue chaque periode de paie (ou une fois par an), sans date fixe. */
final class BankAnticipatedChargeType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $months = [];
        foreach (BankAnticipatedChargeReader::MONTHS as $number => $name) {
            $months[ucfirst($name)] = $number;
        }

        $builder
            ->add('label', TextType::class, ['label' => 'Libellé', 'constraints' => [new NotBlank()], 'help' => 'Par exemple « Coiffeur ». Il sert aussi à reconnaître la dépense quand vous la saisissez.'])
            ->add('amount', NumberType::class, ['label' => 'Montant prévu', 'scale' => 2, 'constraints' => [new NotBlank(['message' => 'Indiquez le montant.']), new GreaterThan(0)]])
            ->add('account', ChoiceType::class, ['label' => 'Compte courant', 'choices' => $options['account_choices'], 'help' => 'Compte de la réservation. La dépense réelle peut être payée depuis n\'importe quel compte courant.'])
            ->add('category', ChoiceType::class, ['label' => 'Catégorie', 'choices' => $options['category_choices'], 'placeholder' => '— Choisir —', 'constraints' => [new NotNull(message: 'Choisissez une catégorie.')]])
            ->add('frequency', ChoiceType::class, [
                'label' => 'Fréquence',
                'choices' => ['Chaque période de paie' => BankAnticipatedCharge::FREQUENCY_MONTHLY, 'Une fois par an' => BankAnticipatedCharge::FREQUENCY_YEARLY],
            ])
            ->add('month', ChoiceType::class, [
                'label' => 'Mois',
                'choices' => $months,
                'required' => false,
                'placeholder' => '— Choisir —',
                'help' => 'La période de paie qui se termine ce mois-là (salaire le 25 : mars = du 25/02 au 24/03).',
            ])
            ->add('member', ChoiceType::class, [
                'label' => 'Pour qui',
                'choices' => $options['member_choices'],
                'required' => false,
                'placeholder' => 'D\'après le compte',
            ])
            ->add('startDate', DateType::class, [
                'label' => 'À partir du',
                'widget' => 'single_text',
                'help' => 'Première période concernée : celle qui contient cette date.',
            ])
            ->add('endDate', DateType::class, [
                'label' => 'Jusqu\'au (facultatif)',
                'required' => false,
                'widget' => 'single_text',
                'help' => 'Dernière période concernée : celle qui contient cette date.',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => null,
            'account_choices' => [],
            'category_choices' => [],
            'member_choices' => [],
            'constraints' => [new Callback([self::class, 'validateCharge'])],
        ]);
    }

    public static function validateCharge(mixed $data, ExecutionContextInterface $context): void
    {
        if (!is_array($data)) {
            return;
        }
        if (($data['frequency'] ?? null) === BankAnticipatedCharge::FREQUENCY_YEARLY && ($data['month'] ?? null) === null) {
            $context->buildViolation('Choisissez le mois de la charge annuelle.')->atPath('[month]')->addViolation();
        }
        $start = $data['startDate'] ?? null;
        $end = $data['endDate'] ?? null;
        if ($start instanceof \DateTimeInterface && $end instanceof \DateTimeInterface && $end < $start) {
            $context->buildViolation('La date de fin doit être postérieure ou égale à la date de début.')->atPath('[endDate]')->addViolation();
        }
    }
}
