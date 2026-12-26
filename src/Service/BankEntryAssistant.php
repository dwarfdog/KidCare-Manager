<?php

namespace App\Service;

use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankTransactionRepository;

/**
 * Aide a la saisie: retient, pour chaque libelle deja utilise, la categorie, le sens, la nature et la personne de la
 * derniere saisie. Sert aux suggestions du formulaire, a la categorisation en serie et a la categorisation des lignes
 * venues de la banque.
 */
final class BankEntryAssistant
{
    private const HISTORY = '-24 months';
    private const MAX_SUGGESTIONS = 400;

    /** @var array<int, list<array<string, mixed>>> index par utilisateur, construit une fois par requete */
    private array $cache = [];

    public function __construct(
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    /**
     * Libelles deja saisis, les plus frequents d'abord, avec les valeurs de leur derniere utilisation.
     *
     * @return list<array{label: string, key: string, count: int, type: string, category: ?string, account: ?string, nature: ?string, member: ?string, amount: float}>
     */
    public function suggestions(User $user): array
    {
        return array_map(static function (array $entry): array {
            unset($entry['categories'], $entry['category_entity']);

            return $entry;
        }, array_slice($this->index($user), 0, self::MAX_SUGGESTIONS));
    }

    /**
     * Categorie la plus probable pour un libelle: celle du meme libelle deja saisi, sinon celle d'un
     * libelle connu contenu dans le texte (cas d'un intitule de releve bancaire). Null si rien ne correspond.
     */
    public function suggestCategory(User $user, string $label, bool $income): ?BankCategory
    {
        $needle = BankTransactionFinder::normalize($label);
        if ($needle === '') {
            return null;
        }
        $type = $income ? BankTransaction::TYPE_INCOME : BankTransaction::TYPE_EXPENSE;
        $contained = null;
        foreach ($this->index($user) as $entry) {
            if ($entry['type'] !== $type || $entry['category_entity'] === null) {
                continue;
            }
            if ($entry['key'] === $needle) {
                return $entry['category_entity'];
            }
            // Un libelle connu d'au moins quatre caracteres retrouve dans l'intitule: le plus long l'emporte.
            if (mb_strlen($entry['key']) >= 4 && str_contains($needle, $entry['key']) && ($contained === null || mb_strlen($entry['key']) > mb_strlen($contained['key']))) {
                $contained = $entry;
            }
        }

        return $contained['category_entity'] ?? null;
    }

    /** @return list<array<string, mixed>> */
    private function index(User $user): array
    {
        $userId = (int) $user->getId();
        if (isset($this->cache[$userId])) {
            return $this->cache[$userId];
        }
        $entries = [];
        foreach ($this->transactionRepository->findForSuggestions($user, new \DateTimeImmutable(self::HISTORY)) as $transaction) {
            $label = trim($this->encryption->decrypt($transaction->getEncryptedLabel()));
            $key = BankTransactionFinder::normalize($label) . '|' . $transaction->getType();
            if ($label === '') {
                continue;
            }
            if (!isset($entries[$key])) {
                // Les operations arrivent de la plus recente a la plus ancienne: la premiere vue fixe les valeurs
                // proposees.
                $entries[$key] = [
                    'label' => $label,
                    'key' => BankTransactionFinder::normalize($label),
                    'count' => 0,
                    'type' => $transaction->getType(),
                    'category' => null,
                    'category_entity' => null,
                    'categories' => [],
                    'account' => $transaction->getAccount()?->getPublicId(),
                    'nature' => $transaction->getNature(),
                    'member' => $transaction->getMember()?->getPublicId(),
                    'amount' => $transaction->getAbsoluteAmount(),
                ];
            }
            ++$entries[$key]['count'];
            $category = $transaction->getCategory();
            if ($category !== null && !$category->isArchived()) {
                $entries[$key]['categories'][$category->getId()] ??= ['count' => 0, 'entity' => $category];
                ++$entries[$key]['categories'][$category->getId()]['count'];
            }
        }
        foreach ($entries as $key => $entry) {
            // Categorie proposee: la plus souvent choisie pour ce libelle.
            uasort($entry['categories'], static fn (array $left, array $right): int => $right['count'] <=> $left['count']);
            $best = reset($entry['categories']);
            $entries[$key]['category_entity'] = $best !== false ? $best['entity'] : null;
            $entries[$key]['category'] = $best !== false ? $best['entity']->getPublicId() : null;
        }
        $entries = array_values($entries);
        usort($entries, static fn (array $left, array $right): int => $right['count'] <=> $left['count'] ?: strcmp($left['key'], $right['key']));

        return $this->cache[$userId] = $entries;
    }
}
