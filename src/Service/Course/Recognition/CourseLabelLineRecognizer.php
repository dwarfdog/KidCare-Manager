<?php

namespace App\Service\Course\Recognition;

use App\Entity\CourseProduct;
use App\Entity\User;
use App\Model\CourseLineProposal;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseContentParser;
use App\Service\Course\CourseLabelSimilarity;
use App\Service\Course\CourseUnits;

/**
 * Source locale, sans IA, de quoi creer un article a partir d'une ligne:
 *  - le contenu ecrit dans le libelle (« 6X1,15L »: 6 × 1,15 l);
 *  - le type de produit de l'article du catalogue le plus proche de la ligne, quand il en a un (le pack d'une
 *    eau dont la bouteille seule est deja au catalogue se range sous le meme type).
 * Ce ne sont que des propositions, montrees a cote des champs du nouvel article.
 */
final class CourseLabelLineRecognizer implements CourseLineRecognizerInterface
{
    public function __construct(private readonly BankEncryptionService $encryption)
    {
    }

    public function recognize(User $user, CourseRecognitionRequest $request): array
    {
        $found = [];
        foreach ($request->lines as $index => $line) {
            $content = self::content($line['label']);
            if ($content !== null) {
                $found[$index][] = new CourseLineProposal(CourseLineProposal::SOURCE_LABEL_CONTENT, 'contenu lu dans le libellé du ticket', 0.7, content: $content);
            }
            foreach ($request->known[$index] ?? [] as $proposal) {
                $group = $proposal->article?->getGroup();
                if ($group === null || $group->isArchived()) {
                    continue;
                }
                $brand = $proposal->article->getEncryptedBrand() !== null ? trim((string) $this->encryption->decrypt($proposal->article->getEncryptedBrand())) : '';
                $found[$index][] = new CourseLineProposal(
                    $proposal->source,
                    sprintf('type et marque de l\'article le plus proche de cette ligne (%s)', $proposal->reason),
                    round($proposal->strength * 0.8, 3),
                    type: $group,
                    family: $proposal->article->getCategory(),
                    brand: $brand !== '' ? $brand : null,
                );
                break;
            }
        }

        return $found;
    }

    /**
     * Le contenu ecrit dans un libelle, tel que les champs le saisissent: nombre d'unites × contenu d'une unite.
     *
     * @return array{count: ?float, each: ?float, unit: ?string}|null
     */
    public static function content(string $label): ?array
    {
        $read = CourseContentParser::parse($label);
        if ($read === null) {
            return null;
        }
        if ($read['unit'] === CourseProduct::UNIT_PIECE) {
            return ['count' => (float) $read['quantity'], 'each' => null, 'unit' => null];
        }
        // Le nombre d'unites d'un lot (« 6X1,15L ») se lit a part: le contenu rendu par l'analyse est le total.
        $count = CourseLabelSimilarity::parse($label)['measure']['count'] ?? null;
        $count = $count !== null && $count > 1 ? (float) $count : null;

        return ['count' => $count, 'each' => round($read['quantity'] / ($count ?? 1.0), 3), 'unit' => $read['unit']];
    }

    /** « 6 × 1,15 l », « 12 pièces », « 250 g ». */
    public static function contentText(array $content, ?string $unitLabel = null): string
    {
        $total = $content['each'] !== null ? $content['each'] * ($content['count'] ?? 1.0) : null;
        $text = CourseUnits::pack($content['count'], $total, $content['unit'], $unitLabel);

        return $text !== '' ? $text : ($content['count'] !== null ? CourseUnits::quantity($content['count'], CourseProduct::UNIT_PIECE) . ' ' . CourseUnits::plural(CourseUnits::countLabel($unitLabel), $content['count']) : '');
    }

    public static function getDefaultPriority(): int
    {
        return 50;
    }
}
