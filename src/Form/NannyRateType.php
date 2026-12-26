<?php

namespace App\Form;

use App\Entity\NannyRate;
use App\Service\ApplicationSettings;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\PositiveOrZero;

class NannyRateType extends AbstractType
{
    public function __construct(private readonly ApplicationSettings $settings) {}

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('hourlyRate', MoneyType::class, [
                'label' => 'Prix de l\'heure',
                // Vide: le message de la contrainte, sans toucher au prix deja porte.
                'setter' => static fn (NannyRate $rate, ?float $value): ?NannyRate => $value !== null ? $rate->setHourlyRate($value) : null,
                'currency' => $this->settings->currency(),
                'constraints' => [
                    new NotBlank(['message' => 'Veuillez entrer le prix de l\'heure']),
                    new PositiveOrZero(['message' => 'Le prix de l\'heure doit être positif ou nul']),
                ],
            ])
            ->add('mealRate', MoneyType::class, [
                'label' => 'Prix du repas',
                'setter' => static fn (NannyRate $rate, ?float $value): ?NannyRate => $value !== null ? $rate->setMealRate($value) : null,
                'currency' => $this->settings->currency(),
                'constraints' => [
                    new NotBlank(['message' => 'Veuillez entrer le prix du repas']),
                    new PositiveOrZero(['message' => 'Le prix du repas doit être positif ou nul']),
                ],
            ])
            ->add('effectiveFrom', DateType::class, [
                'label' => 'Date d\'effet',
                'widget' => 'single_text',
                'setter' => static fn (NannyRate $rate, ?\DateTimeInterface $value): ?NannyRate => $value !== null ? $rate->setEffectiveFrom($value) : null,
                'constraints' => [new NotBlank(['message' => 'Veuillez choisir une date d\'effet'])],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => NannyRate::class,
        ]);
    }
}
