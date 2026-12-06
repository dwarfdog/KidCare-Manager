<?php

namespace App\Service\Course\Ai;

use App\Entity\CourseAiChange;
use App\Entity\CourseProductGroup;
use App\Repository\CourseProductGroupRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\CourseUnits;

/**
 * Presentation du journal des changements proposes ou faits par Claude: les changements regroupes par
 * demande, chacun avec sa phrase, son detail et ce qu'on peut encore en faire. Ne decide et n'ecrit rien:
 * les propositions, les decisions et les annulations sont dans CourseAiJournal.
 */
final class CourseAiJournalView
{
    public function __construct(
        private readonly CourseProductGroupRepository $groups,
        private readonly CourseProductOrganizer $organizer,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    /**
     * @param list<CourseAiChange> $changes
     *
     * @return list<array{batch: string, origin: string, at: \DateTimeInterface, changes: list<array<string, mixed>>}>
     */
    public function batches(array $changes): array
    {
        $batches = [];
        foreach ($changes as $change) {
            $view = $this->view($change);
            $batches[$change->getBatchId()] ??= ['batch' => $change->getBatchId(), 'origin' => $view['origin'], 'at' => $change->getCreatedAt(), 'changes' => []];
            $batches[$change->getBatchId()]['changes'][] = $view;
        }

        return array_values($batches);
    }

    /**
     * Un changement, dit en clair.
     *
     * @return array{id: string, kind: string, status: string, origin: string, at: \DateTimeInterface, decidedAt: ?\DateTimeInterface, text: string, details: list<string>, canUndo: bool}
     */
    private function view(CourseAiChange $change): array
    {
        [$before, $after] = [$this->read($change->getEncryptedBefore()), $this->read($change->getEncryptedAfter())];
        $product = $change->getProduct();
        $label = $product !== null ? $this->encryption->decrypt($product->getEncryptedName()) : 'fiche disparue';
        $quote = static fn (mixed $name): string => '« ' . ($name !== null && $name !== '' ? (string) $name : 'sans nom usuel') . ' »';
        $details = [];
        switch ($change->getKind()) {
            case CourseAiJournal::KIND_RENAME:
                $text = sprintf('Renommer le nom usuel %s en %s', $quote($before['name'] ?? null), $quote($after['name'] ?? null));
                break;
            case CourseAiJournal::KIND_JOIN:
                $into = $this->groups->findOneBy(['user' => $change->getUser(), 'publicId' => (string) ($after['group'] ?? '')]);
                $text = sprintf('Réunir le nom usuel %s avec %s', $quote($before['name'] ?? null), $quote($into !== null ? $this->organizer->groupName($into) : ($after['name'] ?? null)));
                if ($into !== null && CourseProductOrganizer::key($this->organizer->groupName($into)) !== CourseProductOrganizer::key((string) ($after['name'] ?? ''))) {
                    $details[] = sprintf('nom proposé pour l\'ensemble : %s', $quote($after['name'] ?? null));
                }
                break;
            case CourseAiJournal::KIND_MOVE:
                $text = sprintf('Rattacher l\'article %s au nom usuel %s (aujourd\'hui : %s)', $quote($label), $quote($after['name'] ?? null), $quote($before['name'] ?? null));
                break;
            case CourseAiJournal::KIND_NAME:
                $text = sprintf('%s a reçu le nom usuel %s', $quote($label), $quote($after['name'] ?? null));
                break;
            case CourseAiJournal::KIND_UNIT:
                $text = sprintf('%s se compare %s', $quote($before['name'] ?? null), self::unitText($after['unit'] ?? null, $after['label'] ?? null));
                if (($before['unit'] ?? null) !== null) {
                    $details[] = 'avant : ' . self::unitText($before['unit'], $before['label'] ?? null);
                }
                break;
            default:
                $text = sprintf('Fiche %s complétée', $quote($label));
                $details = self::fillDetails($before, $after);
        }

        return [
            'id' => $change->getPublicId(),
            'kind' => $change->getKind(),
            'status' => $change->getStatus(),
            'origin' => (string) ($after['origin'] ?? CourseAiJournal::ORIGIN_TIDY),
            'at' => $change->getCreatedAt(),
            'decidedAt' => $change->getDecidedAt(),
            'text' => $text,
            'details' => $details,
            // Un complement qui n'a touche que la famille ne s'annule pas ici.
            'canUndo' => $change->getStatus() === CourseAiChange::STATUS_APPLIED
                && ($change->getKind() !== CourseAiJournal::KIND_FILL || array_intersect(array_keys($after), ['subcategory', 'quantity', 'contentUnit', 'unitCount', 'brand', 'barcode', 'image']) !== []),
        ];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     *
     * @return list<string>
     */
    private static function fillDetails(array $before, array $after): array
    {
        $none = static fn (mixed $value): string => $value !== null && $value !== '' ? (string) $value : 'rien';
        $details = [];
        if (array_key_exists('category', $after)) {
            $details[] = sprintf('famille : %s → %s (ne s\'annule pas ici : elle se change dans la fiche)', $none($before['category'] ?? null), $none($after['category']));
        }
        if (array_key_exists('subcategoryName', $after)) {
            $details[] = sprintf('sous-catégorie : %s → %s', $none($before['subcategoryName'] ?? null), $none($after['subcategoryName']));
        }
        if (array_key_exists('quantity', $after) || array_key_exists('contentUnit', $after)) {
            $details[] = sprintf('contenance : %s', $none(CourseUnits::content(isset($after['quantity']) ? (float) $after['quantity'] : null, $after['contentUnit'] ?? ($before['contentUnit'] ?? null))));
        }
        if (array_key_exists('unitCount', $after)) {
            $details[] = sprintf('nombre d\'unités : %s → %s', $none($before['unitCount'] ?? null), $none($after['unitCount']));
        }
        if (array_key_exists('brand', $after)) {
            $details[] = sprintf('marque : %s → %s', $none($before['brand'] ?? null), $none($after['brand']));
        }
        if (array_key_exists('barcode', $after)) {
            $details[] = sprintf('code-barres : %s → %s', $none($before['barcode'] ?? null), $none($after['barcode']));
        }
        if (array_key_exists('image', $after)) {
            $details[] = ($before['image'] ?? null) === null ? 'photo ajoutée' : 'photo remplacée';
        }

        return $details;
    }

    private static function unitText(?string $unit, ?string $label): string
    {
        return match ($unit) {
            CourseProductGroup::COMPARE_KG => 'au kilo',
            CourseProductGroup::COMPARE_L => 'au litre',
            CourseProductGroup::COMPARE_UNIT => 'à l\'unité' . ($label !== null && $label !== '' ? ' (' . $label . ')' : ''),
            null => 'sans unité de comparaison',
            default => 'à la pièce',
        };
    }

    /** @return array<string, mixed> */
    private function read(string $payload): array
    {
        $state = $payload !== '' ? json_decode($this->encryption->decrypt($payload), true) : null;

        return is_array($state) ? $state : [];
    }
}
