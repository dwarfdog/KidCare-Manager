<?php

namespace App\Model;

use App\Entity\BankAccount;
use App\Entity\BankCategory;

final class BankTransactionListCriteria
{
    public const DEFAULT_PER_PAGE = 25;
    public const STATUS_REAL = 'real';
    public const STATUS_PLANNED = 'planned';

    /**
     * @param string|null $status self::STATUS_REAL, self::STATUS_PLANNED ou null (les deux); utilise par la page Operations
     * @param string|null $search texte cherche dans le libelle, ou montant exact
     * @param int|null    $member identifiant d'une personne du foyer, 0 pour "le foyer", null pour tout le monde
     */
    public function __construct(
        public readonly int $page = 1,
        public readonly ?\DateTimeImmutable $from = null,
        public readonly ?\DateTimeImmutable $to = null,
        public readonly ?BankCategory $category = null,
        public readonly ?string $type = null,
        public readonly ?bool $verified = null,
        public readonly string $sort = 'date',
        public readonly string $direction = 'desc',
        public readonly int $perPage = self::DEFAULT_PER_PAGE,
        public readonly ?BankAccount $account = null,
        public readonly ?string $status = null,
        public readonly ?string $search = null,
        public readonly ?int $member = null,
        public readonly bool $uncategorized = false,
        public readonly ?string $memberToken = null,
    ) {
    }

    public function withPage(int $page): self
    {
        return new self(
            max(1, $page),
            $this->from,
            $this->to,
            $this->category,
            $this->type,
            $this->verified,
            $this->sort,
            $this->direction,
            $this->perPage,
            $this->account,
            $this->status,
            $this->search,
            $this->member,
            $this->uncategorized,
            $this->memberToken,
        );
    }

    /** @return array<string, int|string> */
    public function toQuery(string $prefix, bool $includePage = true): array
    {
        $query = [];
        if ($includePage) {
            $query[$prefix . '_page'] = $this->page;
        }
        if ($this->from !== null) {
            $query[$prefix . '_from'] = $this->from->format('Y-m-d');
        }
        if ($this->to !== null) {
            $query[$prefix . '_to'] = $this->to->format('Y-m-d');
        }
        if ($this->category !== null) {
            $query[$prefix . '_category'] = $this->category->getPublicId();
        } elseif ($this->uncategorized) {
            $query[$prefix . '_category'] = 'none';
        }
        if ($this->type !== null) {
            $query[$prefix . '_type'] = $this->type;
        }
        if ($this->verified !== null) {
            $query[$prefix . '_verified'] = $this->verified ? 'verified' : 'unverified';
        }
        if ($this->sort !== 'date') {
            $query[$prefix . '_sort'] = $this->sort;
        }
        $query[$prefix . '_direction'] = $this->direction;
        if ($this->perPage !== self::DEFAULT_PER_PAGE) {
            $query[$prefix . '_per_page'] = $this->perPage;
        }
        if ($this->account !== null) {
            $query[$prefix . '_account'] = $this->account->getPublicId();
        }
        if ($this->status !== null) {
            $query[$prefix . '_status'] = $this->status;
        }
        if ($this->search !== null) {
            $query[$prefix . '_q'] = $this->search;
        }
        if ($this->memberToken !== null) {
            $query[$prefix . '_member'] = $this->memberToken;
        }

        return $query;
    }
}
