<?php

namespace App\Form;

use App\Entity\BankAccount;
use App\Entity\CourseImportProfile;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotBlank;

final class CourseReceiptUploadType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('file', FileType::class, [
                'label' => 'Ticket ou facture',
                'help' => 'Photo (JPEG, PNG, WEBP, HEIC), PDF, TXT, DOCX, CSV ou XLSX. 20 Mo au plus.',
                'constraints' => [new NotBlank(['message' => 'Aucun fichier n\'a été reçu. Choisissez la photo ou le fichier du ticket.']), new File([
                    'maxSize' => '20M',
                    'mimeTypes' => [
                        'application/pdf',
                        'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp',
                        'image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence',
                        'text/plain', 'text/csv',
                        'application/vnd.ms-excel',
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    ],
                    'mimeTypesMessage' => 'Format non pris en charge. Formats acceptés : photo (JPEG, PNG, WEBP, HEIC), PDF, TXT, DOCX, CSV, XLSX.',
                ])],
            ])
            ->add('account', ChoiceType::class, [
                'label' => 'Compte qui a payé',
                'placeholder' => 'À choisir à la relecture',
                'required' => false,
                'choices' => $options['account_choices'],
                // L'identifiant, pas le rang dans la liste: gardes sur l'appareil sans reseau, ils designent le meme
                // compte plus tard.
                'choice_value' => static fn (?BankAccount $account): string => (string) $account?->getPublicId(),
            ])
            ->add('importProfile', ChoiceType::class, [
                'label' => 'Profil d\'import (CSV/XLSX)',
                'help' => 'Seulement pour un CSV ou un XLSX dont les colonnes ne sont pas reconnues toutes seules.',
                'placeholder' => 'Aucun (colonnes reconnues à leur en-tête)',
                'required' => false,
                'choices' => $options['profile_choices'],
                'choice_value' => static fn (?CourseImportProfile $profile): string => (string) $profile?->getPublicId(),
            ])
            // « 1 » quand l'image est envoyee « Sans retouche » (course_receipt_capture_controller.js).
            ->add('asSent', HiddenType::class, ['required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => null,
            'account_choices' => [],
            'profile_choices' => [],
        ]);
    }
}
