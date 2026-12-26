<?php

namespace App\Service\Course\Recognition;

use App\Entity\CourseCategory;
use App\Entity\CourseLineHint;
use App\Entity\User;
use App\Model\CourseLineProposal;
use App\Repository\CourseCategoryRepository;
use App\Service\Course\CourseProductOrganizer;

/**
 * Source « Claude »: ce que Claude a deja propose pour les libelles des lignes (App\Entity\CourseLineHint).
 *
 * Elle ne fait que lire les indices gardes: aucune demande ne part a l'affichage (les demandes sont faites par
 * App\Service\Course\Recognition\CourseLineHinter, apres la lecture d'un ticket ou a la demande). Chaque indice devient
 * une simple proposition (jamais preselectionnee, jamais appliquee d'office): le type de produit (celui du catalogue
 * quand il existe deja, sinon son nom), la marque, la precision, le contenu, la famille.
 */
final class CourseHintLineRecognizer implements CourseLineRecognizerInterface
{
    public function __construct(
        private readonly CourseLineHinter $hinter,
        private readonly CourseProductOrganizer $organizer,
        private readonly CourseCategoryRepository $categories,
    ) {
    }

    public function recognize(User $user, CourseRecognitionRequest $request): array
    {
        $labels = array_map(static fn (array $line): string => $line['label'], $request->lines);
        $hints = $this->hinter->read($user, $this->hinter->chainKey($request->store, $request->chain), array_values($labels));
        if ($hints === []) {
            return [];
        }
        $families = [];
        foreach ($this->categories->findActiveForUser($user) as $category) {
            $families[mb_strtolower($category->getName())] = $category;
        }
        $types = [];
        $found = [];
        foreach ($labels as $index => $label) {
            $hint = $hints[CourseLineHint::hash($label)] ?? null;
            if ($hint === null) {
                continue;
            }
            $key = CourseProductOrganizer::key($hint['type']);
            if (!array_key_exists($key, $types)) {
                $types[$key] = $this->organizer->typeNamed($user, $hint['type']);
            }
            $type = $types[$key] !== null && !$types[$key]->isArchived() ? $types[$key] : null;
            $family = $hint['family'] !== null ? ($families[mb_strtolower($hint['family'])] ?? null) : null;
            // Claude rend le contenu total du paquet et son nombre d'unites; les champs saisissent nombre × contenu
            // d'une unite.
            $count = $hint['count'] !== null && $hint['count'] > 1 ? $hint['count'] : null;
            $content = $hint['quantity'] !== null && $hint['unit'] !== null
                ? ['count' => $count, 'each' => round($hint['quantity'] / ($count ?? 1.0), 3), 'unit' => $hint['unit']]
                : ($count !== null ? ['count' => $count, 'each' => null, 'unit' => null] : null);
            $found[$index][] = new CourseLineProposal(
                CourseLineHinter::SOURCE,
                CourseLineHinter::REASON,
                $hint['confidence'] === 'high' ? 0.8 : 0.6,
                CourseLineProposal::TRUST_SUGGEST,
                type: $type,
                typeName: $type === null ? $hint['type'] : null,
                // Sous un type du catalogue, l'article prend la famille du type: celle de Claude ne sert qu'a un nouveau type.
                family: $type === null && $family instanceof CourseCategory ? $family : null,
                brand: $hint['brand'],
                precision: $hint['precision'],
                content: $content,
            );
        }

        return $found;
    }

    public static function getDefaultPriority(): int
    {
        return 10;
    }
}
