<?php

namespace App\Form;

use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Service\BankChoiceProvider;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;

/**
 * Controle, dans un formulaire a champs "type" et "category", que la categorie convient au sens choisi (regle de
 * BankChoiceProvider). La categorie deja portee par l'element modifie est acceptee tant que ni son sens ni sa nature
 * (revenu, remboursement...) ne changent. Une nature laissee vide est celle que donne la categorie.
 */
final class BankCategoryDirection
{
    /** @param bool $keepsInitial vrai pour la modification d'un element existant */
    public static function check(FormBuilderInterface $builder, bool $keepsInitial): void
    {
        $initial = $keepsInitial ? (array) $builder->getData() : [];
        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event) use ($initial): void {
            $data = $event->getData();
            $category = is_array($data) ? ($data['category'] ?? null) : null;
            // Un virement, meme recurrent, ne suit pas la regle des depenses et des entrees.
            if (!$category instanceof BankCategory || ($data['transferAccount'] ?? null) !== null) {
                return;
            }
            $type = (string) ($data['type'] ?? '');
            $nature = $data['nature'] ?? null;
            if ($category === ($initial['category'] ?? null) && $type === ($initial['type'] ?? null)) {
                $nature ??= $category->resolveIncomeNature();
                if ($type !== BankTransaction::TYPE_INCOME || $nature === ($initial['nature'] ?? $category->resolveIncomeNature())) {
                    return;
                }
            }
            $refusal = BankChoiceProvider::categoryRefusal($category, $type, $nature);
            if ($refusal !== null) {
                $event->getForm()->get('category')->addError(new FormError($refusal));
            }
        });
    }
}
