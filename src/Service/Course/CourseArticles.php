<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Service\BankEncryptionService;

/**
 * Comment un article du catalogue se nomme et se decrit, a un seul endroit pour tous les ecrans:
 * « Marque · précision · contenu » (« Président · râpé · 250 g », « Cristaline · 6 × 1,15 l »,
 * « Matines · 12 œufs »). Les parties absentes sont passees; sans marque ni precision, le libelle du
 * produit tient lieu de nom.
 */
final class CourseArticles
{
    /** Longueur maximale de la precision d'un article. */
    public const PRECISION_LENGTH = 120;

    public function __construct(private readonly BankEncryptionService $encryption)
    {
    }

    public function name(CourseProduct $product): string
    {
        return (string) $this->encryption->decrypt($product->getEncryptedName());
    }

    /** Type de produit en service d'un article, ou null s'il n'en a pas. */
    public function typeName(CourseProduct $product): ?string
    {
        $group = $product->getGroup();

        return $group !== null && !$group->isArchived() ? self::clean($this->encryption->decrypt($group->getEncryptedName())) : null;
    }

    public function brand(CourseProduct $product): ?string
    {
        return self::clean($product->getEncryptedBrand() !== null ? $this->encryption->decrypt($product->getEncryptedBrand()) : null);
    }

    public function precision(CourseProduct $product): ?string
    {
        return self::clean($product->getEncryptedPrecision() !== null ? $this->encryption->decrypt($product->getEncryptedPrecision()) : null);
    }

    /** Pose (ou retire, avec une chaine vide) la precision d'un article. */
    public function setPrecision(CourseProduct $product, ?string $precision, bool $byMachine = false): void
    {
        $precision = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $precision) ?? ''), 0, self::PRECISION_LENGTH);
        // Precision ecrite ou videe a la main: exclue des traitements automatiques de Claude.
        if ($precision !== (string) $this->precision($product)) {
            $product->setPrecisionByUser(!$byMachine);
        }
        $product->setEncryptedPrecision($precision !== '' ? $this->encryption->encrypt($precision) : null);
    }

    /** Nom de l'unite comptee qui vaut pour cet article (celui de son type, sinon le sien); null: « pièce ». */
    public function unitLabel(CourseProduct $product): ?string
    {
        $group = $product->getGroup();
        if ($group !== null && !$group->isArchived()) {
            return $group->getCompareLabel();
        }

        return $product->getCompareLabel();
    }

    /** « 6 × 1,15 l », « 12 œufs », « 250 g »; chaine vide quand rien n'est connu. */
    public function pack(CourseProduct $product): string
    {
        return CourseUnits::pack($product->getUnitCount(), $product->getPackageQuantity(), $product->getContentUnit(), $this->unitLabel($product));
    }

    /** « Marque · précision · contenu ». */
    public function label(CourseProduct $product): string
    {
        return CourseUnits::article($this->brand($product), $this->precision($product), $this->pack($product), $this->name($product));
    }

    /**
     * Libelle de la fiche, a montrer sous label() quand il n'y figure pas deja: deux articles de types differents
     * peuvent porter le meme « Marque · précision · contenu ». Null: rien de plus a montrer.
     */
    public function cardName(CourseProduct $product): ?string
    {
        $name = self::clean($this->name($product));

        return $name !== null && !str_contains(CourseChains::fold($this->label($product)), CourseChains::fold($name)) ? $name : null;
    }

    /**
     * Ce que montrent les champs « Nombre d'unités dans le paquet » × « Contenu d'une unité » d'un article.
     *
     * @return array{count: ?float, each: ?float, unit: ?string}
     */
    public function fields(CourseProduct $product): array
    {
        return CourseProductManager::contentFields($product);
    }

    /**
     * La proposition en attente (de Claude, ou lue dans un libelle de ticket) pour le contenu d'un article, telle
     * qu'elle se montre a cote des champs (jamais dedans) et telle que « Reprendre » la recopie: nombre d'unites,
     * contenu d'une unite, unite.
     *
     * @return array{count: ?float, each: ?float, unit: ?string, quantity: ?float, text: string, source: string}|null null: rien de propose (ou rien d'autre que ce qui est deja enregistre)
     */
    public function proposal(CourseProduct $product): ?array
    {
        $content = $product->getProposedContent();
        $content = $content !== null && in_array($content['unit'], CourseProduct::CONTENT_UNITS, true) ? $content : null;
        $count = $product->getProposedCount();
        $count = $count !== null && $count > 0 ? $count : null;
        return $content === null && $count === null ? null : $this->suggested($product, $content, $count, $product->getProposedSource() === CourseProduct::PROPOSED_BY_TICKET ? 'le libellé d\'un ticket' : 'Claude');
    }

    /**
     * Un contenu a montrer a cote des champs, avec sa source: « Claude » ou « le libellé d'un ticket » (gardes sur
     * l'article), « Open Food Facts » (lu a l'instant).
     *
     * @param array{quantity: float, unit: string}|null $content contenu du paquet entier
     *
     * @return array{count: ?float, each: ?float, unit: ?string, quantity: ?float, text: string, source: string}
     */
    public function suggested(CourseProduct $product, ?array $content, ?float $count, string $source): array
    {
        // Le contenu propose est celui du paquet entier: il se partage entre les unites du paquet.
        $packCount = $count ?? $product->getUnitCount();
        $label = $this->unitLabel($product);
        $text = CourseUnits::pack($packCount, $content['quantity'] ?? null, $content['unit'] ?? null, $label);

        return [
            'count' => $count,
            'each' => $content !== null ? round($content['quantity'] / ($packCount !== null && $packCount > 0 ? $packCount : 1.0), 3) : null,
            'unit' => $content['unit'] ?? null,
            'quantity' => $content['quantity'] ?? null,
            'text' => $text !== '' ? $text : CourseUnits::quantity($count ?? 1.0, CourseProduct::UNIT_PIECE) . ' ' . CourseUnits::plural(CourseUnits::countLabel($label), $count ?? 1.0),
            'source' => $source,
        ];
    }

    private static function clean(?string $text): ?string
    {
        $text = $text !== null ? trim($text) : '';

        return $text !== '' ? $text : null;
    }
}
