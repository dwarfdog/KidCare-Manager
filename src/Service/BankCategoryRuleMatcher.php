<?php

namespace App\Service;

use App\Entity\BankCategoryRule;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankCategoryRuleRepository;

/**
 * Applique les regles de categorisation a une operation sans categorie.
 */
final class BankCategoryRuleMatcher
{
    private const MAX_PATTERN_LENGTH = 200;

    /** Nombre maximal de retours en arriere accordes a une expression reguliere saisie par l'utilisateur. */
    private const REGEX_BACKTRACK_LIMIT = '20000';

    private const TYPE_RANK = [
        BankCategoryRule::MATCH_EXACT => 4,
        BankCategoryRule::MATCH_STARTS => 3,
        BankCategoryRule::MATCH_CONTAINS => 2,
        BankCategoryRule::MATCH_REGEX => 1,
    ];

    public function __construct(
        private readonly BankCategoryRuleRepository $rules,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    /**
     * Donne une categorie a l'operation si une regle correspond. La regle la plus precise l'emporte:
     * propre au compte, puis type de correspondance le plus strict, puis priorite la plus elevee.
     * Une regle dont la categorie est archivee est sans effet.
     */
    public function apply(User $user, BankTransaction $transaction): ?BankCategoryRule
    {
        if ($transaction->getCategory() !== null) {
            return null;
        }

        $label = $this->encryption->decrypt($transaction->getEncryptedLabel());
        $amount = $transaction->getAbsoluteAmount();
        $matches = [];
        foreach ($this->rules->findActiveForUser($user) as $rule) {
            if ($rule->getCategory()?->isArchived()) {
                continue;
            }
            if ($rule->getAccount() !== null && $rule->getAccount() !== $transaction->getAccount()) {
                continue;
            }
            if ($rule->getMinimumAmount() !== null && $amount < $rule->getMinimumAmount()) {
                continue;
            }
            if ($rule->getMaximumAmount() !== null && $amount > $rule->getMaximumAmount()) {
                continue;
            }
            if ($this->matches($rule, $label)) {
                $matches[] = $rule;
            }
        }

        usort($matches, static function (BankCategoryRule $left, BankCategoryRule $right): int {
            return [$right->getAccount() !== null, self::TYPE_RANK[$right->getMatchType()] ?? 0, $right->getPriority()]
                <=> [$left->getAccount() !== null, self::TYPE_RANK[$left->getMatchType()] ?? 0, $left->getPriority()];
        });

        $winner = $matches[0] ?? null;
        if ($winner !== null) {
            $transaction->setCategory($winner->getCategory());
        }

        return $winner;
    }

    /** Refuse un motif vide, trop long, ou une expression reguliere qui ne compile pas. */
    public function assertValidPattern(string $matchType, string $pattern): void
    {
        if ($pattern === '') {
            throw new \InvalidArgumentException('Le motif est obligatoire.');
        }
        if (mb_strlen($pattern) > self::MAX_PATTERN_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Le motif ne peut pas dépasser %d caractères.', self::MAX_PATTERN_LENGTH));
        }
        if ($matchType === BankCategoryRule::MATCH_REGEX && @preg_match($pattern, '') === false) {
            throw new \InvalidArgumentException('Expression régulière invalide. Exemple valide : /netflix|spotify/i');
        }
    }

    private function matches(BankCategoryRule $rule, string $label): bool
    {
        $pattern = $rule->getPattern();
        $normalized = mb_strtolower($label);
        $needle = mb_strtolower($pattern);

        return match ($rule->getMatchType()) {
            BankCategoryRule::MATCH_EXACT => $normalized === $needle,
            BankCategoryRule::MATCH_STARTS => str_starts_with($normalized, $needle),
            BankCategoryRule::MATCH_REGEX => $this->regexMatches($pattern, $label),
            default => $needle !== '' && str_contains($normalized, $needle),
        };
    }

    /**
     * Une expression saisie par l'utilisateur ne doit jamais bloquer l'enregistrement d'une operation:
     * le moteur est bride le temps de la comparaison, et toute erreur vaut "ne correspond pas".
     */
    private function regexMatches(string $pattern, string $label): bool
    {
        $previousLimit = ini_set('pcre.backtrack_limit', self::REGEX_BACKTRACK_LIMIT);
        try {
            return @preg_match($pattern, $label) === 1;
        } finally {
            if ($previousLimit !== false) {
                ini_set('pcre.backtrack_limit', $previousLimit);
            }
        }
    }
}
