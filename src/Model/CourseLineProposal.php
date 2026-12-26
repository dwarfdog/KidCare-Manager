<?php

namespace App\Model;

use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;

/**
 * Ce qu'une source propose pour une ligne de ticket: un article du catalogue, ou de quoi en creer un (type de produit,
 * famille, marque, precision, contenu). Chaque proposition dit d'ou elle vient, pourquoi, et avec quelle force.
 *
 * Regle d'affichage, la meme que partout: une proposition n'est jamais appliquee a un champ en silence. Elle est
 * montree a cote, avec un bouton qui la reprend. Seule exception, la preselection de l'article d'une ligne a la
 * relecture: TRUST_SURE et TRUST_CHECK (ce dernier affiche « à vérifier »).
 */
final class CourseLineProposal
{
    /** Rapprochement sur: le seul admis quand un ticket est confirme sans relecture. */
    public const TRUST_SURE = 'sure';
    /** Preselectionne a la relecture, avec la mention « à vérifier ». */
    public const TRUST_CHECK = 'check';
    /** Simple proposition: listee en premier dans le choix de l'article, jamais preselectionnee. */
    public const TRUST_SUGGEST = 'suggest';

    public const SOURCE_BARCODE = 'barcode';
    public const SOURCE_SHOP_LABEL = 'shop-label';
    public const SOURCE_NAME = 'name';
    public const SOURCE_CHAIN_LABEL = 'chain-label';
    public const SOURCE_SIMILAR_LABEL = 'similar-label';
    public const SOURCE_ARTICLE_NAME = 'article-name';
    public const SOURCE_LABEL_CONTENT = 'label-content';

    /**
     * @param string                                                 $source   d'ou vient la proposition (constantes SOURCE_*, ou le nom d'une autre source: « claude »)
     * @param string                                                 $reason   la raison, en clair, telle qu'elle est montree (« même libellé déjà vu chez Kaufland »)
     * @param float                                                  $strength de 0 a 1
     * @param array{count: ?float, each: ?float, unit: ?string}|null $content  nombre d'unites x contenu d'une unite (g, kg, ml ou l)
     * @param string|null                                            $typeName type de produit propose quand il n'existe pas encore ($type sinon)
     */
    public function __construct(
        public readonly string $source,
        public readonly string $reason,
        public readonly float $strength,
        public readonly string $trust = self::TRUST_SUGGEST,
        public readonly ?CourseProduct $article = null,
        public readonly ?CourseProductGroup $type = null,
        public readonly ?string $typeName = null,
        public readonly ?CourseCategory $family = null,
        public readonly ?string $brand = null,
        public readonly ?string $precision = null,
        public readonly ?array $content = null,
    ) {
    }

    /** Vrai quand la proposition suffit a preselectionner son article a la relecture. */
    public function preselects(): bool
    {
        return $this->article !== null && in_array($this->trust, [self::TRUST_SURE, self::TRUST_CHECK], true);
    }

    public function with(string $trust): self
    {
        return new self($this->source, $this->reason, $this->strength, $trust, $this->article, $this->type, $this->typeName, $this->family, $this->brand, $this->precision, $this->content);
    }
}
