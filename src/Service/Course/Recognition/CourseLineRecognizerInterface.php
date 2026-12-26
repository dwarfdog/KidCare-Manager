<?php

namespace App\Service\Course\Recognition;

use App\Entity\User;
use App\Model\CourseLineProposal;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Une source de propositions pour les lignes d'un ticket: a quel article du catalogue chaque ligne
 * correspond, ou de quoi en creer un (type de produit, famille, marque, precision, contenu).
 *
 * Pour ajouter une source (une reconnaissance par Claude des libelles restes inconnus, par exemple): une classe qui
 * implemente cette interface suffit, elle est enregistree automatiquement. Elle recoit toutes les lignes du ticket en
 * une fois (un seul appel pour tout le ticket) et ce que les sources passees avant elle ont deja propose
 * ($request->known): a elle de se limiter aux lignes qui en ont besoin ($request->unknown()). Les sources sont appelees
 * par priorite decroissante (getDefaultPriority()); les sources locales, sans IA, sont a 100 et 50.
 *
 * Rien de ce qu'une source propose n'est applique sans validation: voir App\Model\CourseLineProposal. Une source qui
 * n'est pas un rapprochement local ne doit rendre que des propositions TRUST_SUGGEST.
 */
#[AutoconfigureTag('app.course_line_recognizer')]
interface CourseLineRecognizerInterface
{
    /**
     * @return array<int, list<CourseLineProposal>> propositions par rang de ligne (les rangs de $request->lines); une ligne sans proposition peut etre omise
     */
    public function recognize(User $user, CourseRecognitionRequest $request): array;

    public static function getDefaultPriority(): int;
}
