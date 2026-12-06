<?php

namespace App\Service;

use App\Entity\BankTransaction;
use App\Entity\User;
use App\Model\BankTransactionListCriteria;
use App\Repository\BankHouseholdMemberRepository;
use Symfony\Component\HttpFoundation\Request;

/**
 * Traduit les parametres d'URL des listes d'operations en criteres valides.
 * Les parametres sont prefixes ("real_", "planned_", "list_") pour que plusieurs listes cohabitent.
 */
final class BankTransactionListRequest
{
    public const TYPES = [
        BankTransaction::TYPE_INCOME => 'Revenu',
        BankTransaction::TYPE_EXPENSE => 'Dépense',
        BankTransaction::TYPE_TRANSFER_IN => 'Virement entrant',
        BankTransaction::TYPE_TRANSFER_OUT => 'Virement sortant',
    ];

    private const ACCOUNT_LIST_PARAMETERS = [
        'real_page', 'real_from', 'real_to', 'real_category', 'real_type', 'real_verified', 'real_sort', 'real_direction', 'real_per_page',
        'planned_from', 'planned_to', 'planned_category', 'planned_type', 'planned_sort', 'planned_direction', 'planned_scope',
    ];

    public function __construct(
        private readonly BankRequestResolver $resolver,
        private readonly BankHouseholdMemberRepository $memberRepository,
    ) {
    }

    public function criteria(User $user, Request $request, string $prefix, string $defaultDirection, int $defaultPerPage = BankTransactionListCriteria::DEFAULT_PER_PAGE): BankTransactionListCriteria
    {
        $type = (string) $request->query->get($prefix . '_type', '');
        $verified = match ((string) $request->query->get($prefix . '_verified', '')) {
            'verified' => true,
            'unverified' => false,
            default => null,
        };
        $sort = (string) $request->query->get($prefix . '_sort', 'date');
        $direction = strtolower((string) $request->query->get($prefix . '_direction', $defaultDirection));
        $perPage = $request->query->getInt($prefix . '_per_page', $defaultPerPage);
        $status = (string) $request->query->get($prefix . '_status', '');
        $search = mb_substr(trim((string) $request->query->get($prefix . '_q', '')), 0, 80);
        $uncategorized = $request->query->get($prefix . '_category') === 'none';
        // Personne du foyer: "-" designe le foyer lui-meme, sinon l'identifiant public d'une personne.
        $memberToken = (string) $request->query->get($prefix . '_member', '');
        $member = null;
        if ($memberToken === '-') {
            $member = 0;
        } elseif ($memberToken !== '') {
            $member = $this->memberRepository->findOneForUser($user, $memberToken)?->getId();
        }

        return new BankTransactionListCriteria(
            max(1, $request->query->getInt($prefix . '_page', 1)),
            $this->resolver->nullableDate($request, $prefix . '_from'),
            $this->resolver->nullableDate($request, $prefix . '_to'),
            $uncategorized ? null : $this->resolver->categoryFromQuery($user, $request, $prefix . '_category'),
            isset(self::TYPES[$type]) ? $type : null,
            $prefix === 'planned' ? null : $verified,
            in_array($sort, ['date', 'amount', 'category'], true) ? $sort : 'date',
            in_array($direction, ['asc', 'desc'], true) ? $direction : $defaultDirection,
            in_array($perPage, [25, 50, 100], true) ? $perPage : $defaultPerPage,
            $this->resolver->accountFromQuery($user, $request, $prefix . '_account'),
            in_array($status, [BankTransactionListCriteria::STATUS_REAL, BankTransactionListCriteria::STATUS_PLANNED], true) ? $status : null,
            $search !== '' ? $search : null,
            $member,
            $uncategorized,
            $member !== null ? $memberToken : null,
        );
    }

    /**
     * Ne garde que les parametres connus des listes d'un compte (retour apres une action).
     *
     * @param array<string, mixed> $parameters
     *
     * @return array<string, string>
     */
    public function sanitizeAccountParameters(array $parameters): array
    {
        $sanitized = [];
        foreach (self::ACCOUNT_LIST_PARAMETERS as $name) {
            if (!array_key_exists($name, $parameters) || !is_scalar($parameters[$name])) {
                continue;
            }
            $value = trim((string) $parameters[$name]);
            if ($value !== '') {
                $sanitized[$name] = $value;
            }
        }

        return $sanitized;
    }
}
