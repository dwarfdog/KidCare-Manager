<?php

namespace App\Service\Course\Ai;

use App\Entity\CourseAiChange;
use App\Entity\CourseProductGroup;
use App\Repository\CourseProductGroupRepository;
use App\Repository\CourseProductRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\CourseUnits;

/**
 * Presentation du journal des changements proposes ou faits par Claude: les changements regroupes par
 * demande, chacun avec sa phrase, son detail et les actions encore possibles. Ne decide et n'ecrit rien:
 * les propositions, les decisions et les annulations sont dans CourseAiJournal.
 */
final class CourseAiJournalView
{
    public function __construct(
        private readonly CourseProductGroupRepository $groups,
        private readonly CourseProductRepository $products,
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
     * Vrai quand ce que le changement designe n'est plus en service: article archive ou reuni a un autre, type de
     * produit archive ou reuni a un autre. L'annuler ecrirait sur une fiche archivee et remettrait en service un type
     * vide.
     */
    public function gone(CourseAiChange $change): bool
    {
        if (in_array($change->getKind(), [CourseAiJournal::KIND_MOVE, CourseAiJournal::KIND_NAME, CourseAiJournal::KIND_FILL], true)) {
            return $change->getProduct() === null || $change->getProduct()->isArchived();
        }
        $before = $this->read($change->getEncryptedBefore());
        // Reunion de deux types: c'est le type garde qui doit etre en service, avec au moins un des articles qu'il
        // avait recus.
        $group = $this->groups->findOneBy(['user' => $change->getUser(), 'publicId' => (string) ($before['into'] ?? $before['group'] ?? '')]);
        if ($group === null || $group->isArchived()) {
            return true;
        }
        $moved = isset($before['into']) ? array_map('strval', (array) ($before['products'] ?? [])) : [];

        return $moved !== [] && $this->products->count(['user' => $change->getUser(), 'publicId' => $moved, 'archivedAt' => null]) === 0;
    }

    /**
     * Un changement, en clair.
     *
     * @return array{id: string, kind: string, status: string, origin: string, at: \DateTimeInterface, decidedAt: ?\DateTimeInterface, accepted: bool, text: string, details: list<string>, canUndo: bool}
     */
    private function view(CourseAiChange $change): array
    {
        [$before, $after] = [$this->read($change->getEncryptedBefore()), $this->read($change->getEncryptedAfter())];
        $product = $change->getProduct();
        $label = $product !== null ? $this->encryption->decrypt($product->getEncryptedName()) : 'fiche disparue';
        $quote = static fn (mixed $name): string => '« ' . ($name !== null && $name !== '' ? (string) $name : 'sans type de produit') . ' »';
        $details = [];
        switch ($change->getKind()) {
            case CourseAiJournal::KIND_RENAME:
                $text = sprintf($change->getStatus() === CourseAiChange::STATUS_PROPOSED || isset($before['into']) ? 'Renommer le type de produit %s en %s' : 'Le type de produit %s s\'appelle maintenant %s', $quote($before['name'] ?? null), $quote($after['name'] ?? null));
                break;
            case CourseAiJournal::KIND_JOIN:
                $into = $this->groups->findOneBy(['user' => $change->getUser(), 'publicId' => (string) ($after['group'] ?? '')]);
                $text = sprintf('Réunir le type de produit %s avec %s', $quote($before['name'] ?? null), $quote($into !== null ? $this->organizer->groupName($into) : ($after['name'] ?? null)));
                if ($into !== null && CourseProductOrganizer::key($this->organizer->groupName($into)) !== CourseProductOrganizer::key((string) ($after['name'] ?? ''))) {
                    $details[] = sprintf('nom proposé pour l\'ensemble : %s', $quote($after['name'] ?? null));
                }
                break;
            case CourseAiJournal::KIND_MOVE:
                $text = $change->getStatus() === CourseAiChange::STATUS_PROPOSED
                    ? sprintf('Rattacher l\'article %s au type de produit %s (aujourd\'hui : %s)', $quote($label), $quote($after['name'] ?? null), $quote($before['name'] ?? null))
                    : sprintf('L\'article %s est passé du type de produit %s au type %s', $quote($label), $quote($before['name'] ?? null), $quote($after['name'] ?? null));
                break;
            case CourseAiJournal::KIND_NAME:
                $text = sprintf('%s a reçu le type de produit %s', $quote($label), $quote($after['name'] ?? null));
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

        $gone = $change->getStatus() === CourseAiChange::STATUS_APPLIED && $this->gone($change);
        if ($gone) {
            $details[] = 'ne s\'annule plus : l\'article ou le type de produit a été archivé ou réuni à un autre depuis';
        }

        return [
            'id' => $change->getPublicId(),
            'kind' => $change->getKind(),
            'status' => $change->getStatus(),
            'origin' => (string) ($after['origin'] ?? CourseAiJournal::ORIGIN_TIDY),
            'at' => $change->getCreatedAt(),
            'decidedAt' => $change->getDecidedAt(),
            // Une proposition acceptee garde sa signature; ce que Claude a fait d'office n'a jamais ete demande.
            'accepted' => $change->getStatus() === CourseAiChange::STATUS_APPLIED && isset($after['signature']),
            'text' => $text,
            'details' => $details,
            // Un complement qui n'a touche que la famille ne s'annule pas ici, ni un changement dont l'article ou le
            // type n'est plus en service.
            'canUndo' => $change->getStatus() === CourseAiChange::STATUS_APPLIED && !$gone
                && ($change->getKind() !== CourseAiJournal::KIND_FILL || array_intersect(array_keys($after), ['subcategory', 'quantity', 'contentUnit', 'unitCount', 'brand', 'precision', 'barcode', 'image']) !== []),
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
            $details[] = sprintf('contenu : %s', $none(CourseUnits::content(isset($after['quantity']) ? (float) $after['quantity'] : null, $after['contentUnit'] ?? ($before['contentUnit'] ?? null))));
        }
        if (array_key_exists('unitCount', $after)) {
            $details[] = sprintf('nombre d\'unités : %s → %s', $none($before['unitCount'] ?? null), $none($after['unitCount']));
        }
        if (array_key_exists('brand', $after)) {
            $details[] = sprintf('marque : %s → %s', $none($before['brand'] ?? null), $none($after['brand']));
        }
        if (array_key_exists('precision', $after)) {
            $details[] = sprintf('précision : %s → %s', $none($before['precision'] ?? null), $none($after['precision']));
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
