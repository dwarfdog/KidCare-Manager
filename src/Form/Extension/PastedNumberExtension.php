<?php

namespace App\Form\Extension;

use App\Service\FrenchNumber;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Un champ de nombre ou de montant est un champ de texte lu par FrenchNumber: « 1 234,56 € », espaces insecables
 * comprises. Ce qui n'est pas un nombre est refuse et reste dans le champ. Option « percentage »: « % » accepte a la fin.
 * Option « signed »: le montant peut etre negatif, le telephone montre un clavier qui a la touche « - ».
 */
final class PastedNumberExtension extends AbstractTypeExtension
{
    public static function getExtendedTypes(): iterable
    {
        return [NumberType::class, MoneyType::class];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['percentage' => false, 'signed' => false, 'invalid_message' => 'Ce n\'est pas un nombre : écrivez par exemple 12,50.']);
        $resolver->setAllowedTypes('percentage', 'bool');
        $resolver->setAllowedTypes('signed', 'bool');
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $percent = $options['percentage'] === true;
        // Ajoute en dernier: il lit la saisie avant les conversions du champ, qui recoivent un nombre au point decimal.
        $builder->addViewTransformer(new CallbackTransformer(
            static fn (mixed $value): mixed => $value,
            static function (mixed $typed) use ($percent): mixed {
                if (!is_string($typed)) {
                    return $typed;
                }
                if (preg_match('/^\s*$/u', $typed) === 1) {
                    return '';
                }
                $number = FrenchNumber::parse($typed, $percent);
                if ($number === null) {
                    throw new TransformationFailedException('Saisie refusee.', 0, null, FrenchNumber::refusal($typed, $percent));
                }

                return FrenchNumber::canonical($percent ? (string) preg_replace('/%\s*$/u', '', $typed) : $typed);
            },
        ));
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $view->vars['attr']['inputmode'] = $options['signed'] === true ? 'text' : 'decimal';
    }
}
