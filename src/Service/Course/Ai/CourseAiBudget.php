<?php

namespace App\Service\Course\Ai;

use App\Entity\CourseAiUsage;
use App\Entity\CourseReceipt;
use App\Entity\CourseSettings;
use App\Entity\User;
use App\Repository\CourseSettingsRepository;
use App\Security\AdminAccounts;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Le budget Claude d'un compte, unique pour toutes les fonctions (lecture des tickets, recherche des
 * produits, rangement du catalogue, prix du jour), par mois civil, tenu en dollars et montre en euros au
 * taux fixe du parametre app.courses.ai_euro_rate.
 *
 *  - Compte ordinaire: trois paliers (CourseSettings::AI_PLANS). L'utilisateur en choisit un; il ne vaut
 *    qu'une fois marque paye (markPaid(), appele aujourd'hui par le panneau d'administration, demain par le
 *    module de paiement). Sans palier paye, aucune demande ne part. Un palier paye vaut jusqu'a son retrait;
 *    quand un autre est choisi, l'ancien reste actif en attendant le paiement du nouveau.
 *  - Administrateur: pas de palier, un garde-fou mensuel modifiable (100 $ au depart).
 *
 * Avant chaque demande, son cout maximal est reserve (reserve()): elle n'est pas lancee s'il depasse ce qui
 * reste, et deux demandes simultanees ne peuvent pas se partager le meme reste (verrou par compte). La
 * reservation est une ligne de course_ai_usage au statut « reserved », ecrite aussitot; settle() la remplace
 * par le cout reel. Une reservation restee sans suite (processus interrompu) garde sa somme: l'appel a pu
 * etre facture.
 */
class CourseAiBudget
{
    private const STALE_AFTER = '-2 hours';

    public function __construct(
        private readonly CourseSettingsRepository $settings,
        private readonly Connection $connection,
        private readonly EntityManagerInterface $entityManager,
        private readonly LockFactory $lockFactory,
        private readonly float $aiEuroRate,
    ) {
    }

    public function isAdmin(User $user): bool
    {
        return in_array(AdminAccounts::ROLE, $user->getRoles(), true);
    }

    /** Limite du mois en dollars; null: aucun palier paye, les fonctions de Claude sont fermees. */
    public function limit(User $user): ?float
    {
        $settings = $this->settings->forUser($user);
        if ($this->isAdmin($user)) {
            return (float) $settings->getAiAdminCap();
        }

        return $settings->getAiPlanPaid() !== null ? (float) $settings->getAiPlanPaid() : null;
    }

    /** Consomme du mois civil en dollars, toutes fonctions confondues, reservations en cours comprises. */
    public function spent(User $user, ?\DateTimeInterface $day = null): float
    {
        $from = \DateTimeImmutable::createFromInterface($day ?? new \DateTimeImmutable())->modify('first day of this month')->setTime(0, 0);

        return round((float) $this->connection->fetchOne(
            'SELECT COALESCE(SUM(estimated_cost), 0) FROM course_ai_usage WHERE user_id = ? AND created_at >= ? AND created_at < ?',
            [(int) $user->getId(), $from->format('Y-m-d H:i:s'), $from->modify('first day of next month')->format('Y-m-d H:i:s')]
        ), 4);
    }

    /** Vrai quand une demande a Claude peut etre tentee: un budget existe et il en reste. */
    public function isOpen(User $user): bool
    {
        $limit = $this->limit($user);

        return $limit !== null && $this->spent($user) < $limit;
    }

    public function euros(float $dollars): float
    {
        return round($dollars * $this->aiEuroRate, 2);
    }

    /**
     * Tout ce que les ecrans montrent du budget.
     *
     * @return array{admin: bool, chosen: ?int, paid: ?int, paidAt: ?\DateTimeInterface, awaiting: bool, limit: ?float, spent: float, remaining: float, open: bool, percent: int, rate: float, limitEuro: ?float, spentEuro: float, remainingEuro: float, adminCap: int, plans: list<array{dollars: int, euros: float}>}
     */
    public function status(User $user): array
    {
        $settings = $this->settings->forUser($user);
        $limit = $this->limit($user);
        $spent = $this->spent($user);
        $remaining = $limit !== null ? max(0.0, round($limit - $spent, 4)) : 0.0;

        return [
            'admin' => $this->isAdmin($user),
            'chosen' => $settings->getAiPlanChosen(),
            'paid' => $settings->getAiPlanPaid(),
            'paidAt' => $settings->getAiPlanPaidAt(),
            'awaiting' => $settings->isAiPlanAwaitingPayment(),
            'limit' => $limit,
            'spent' => $spent,
            'remaining' => $remaining,
            'open' => $limit !== null && $spent < $limit,
            'percent' => $limit !== null && $limit > 0 ? (int) min(100, round($spent / $limit * 100)) : 0,
            'rate' => $this->aiEuroRate,
            'limitEuro' => $limit !== null ? $this->euros($limit) : null,
            'spentEuro' => $this->euros($spent),
            'remainingEuro' => $this->euros($remaining),
            'adminCap' => $settings->getAiAdminCap(),
            'plans' => array_map(fn (int $plan): array => ['dollars' => $plan, 'euros' => $this->euros($plan)], CourseSettings::AI_PLANS),
        ];
    }

    /**
     * Reserve le cout maximal d'une demande et rend la ligne de suivi, a completer puis a passer a settle().
     *
     * @throws CourseAiBudgetException quand la demande ne doit pas partir
     */
    public function reserve(User $user, string $model, string $purpose, string $trigger, float $estimate, int $products = 0, ?CourseReceipt $receipt = null): CourseAiUsage
    {
        $estimate = max(0.0001, round($estimate, 4));
        $lock = $this->lockFactory->createLock('course-ai-budget-' . (int) $user->getId(), 60);
        $lock->acquire(true);
        try {
            // Une reservation restee sans suite n'est plus « en cours »; sa somme reste comptee.
            $this->connection->executeStatement(
                'UPDATE course_ai_usage SET status = ? WHERE user_id = ? AND status = ? AND created_at < ?',
                [CourseAiUsage::STATUS_ERROR, (int) $user->getId(), CourseAiUsage::STATUS_RESERVED, (new \DateTimeImmutable(self::STALE_AFTER))->format('Y-m-d H:i:s')]
            );
            $limit = $this->limit($user);
            if ($limit === null) {
                throw new CourseAiBudgetException($this->closedMessage($user));
            }
            $spent = $this->spent($user);
            if ($spent + $estimate > $limit + 0.00005) {
                throw new CourseAiBudgetException(sprintf(
                    'Budget Claude du mois : il reste %s sur %s, et cette demande peut coûter jusqu\'à %s. Elle n\'a pas été lancée.',
                    $this->money(max(0.0, $limit - $spent)),
                    $this->money($limit),
                    $this->money($estimate)
                ));
            }
            $blank = new CourseAiUsage();
            $this->connection->insert('course_ai_usage', [
                'user_id' => (int) $user->getId(),
                'receipt_id' => $receipt?->getId(),
                'public_id' => $blank->getPublicId(),
                'model' => $model,
                'trigger_kind' => $trigger,
                'status' => CourseAiUsage::STATUS_RESERVED,
                'input_tokens' => 0,
                'output_tokens' => 0,
                'estimated_cost' => number_format($estimate, 4, '.', ''),
                'adopted' => 0,
                'created_at' => $blank->getCreatedAt()->format('Y-m-d H:i:s'),
                'purpose' => $purpose,
                'web_searches' => 0,
                'products' => $products,
            ]);
            $id = (int) $this->connection->lastInsertId();
        } finally {
            $lock->release();
        }

        return $this->entityManager->find(CourseAiUsage::class, $id) ?? throw new \LogicException('Réservation introuvable.');
    }

    /**
     * Remplace la reservation par ce qui a ete reellement consomme, tout de suite (sans attendre
     * l'enregistrement du reste). Une ligne encore « reserved » veut dire que l'appel n'a rien rendu.
     */
    public function settle(CourseAiUsage $usage): void
    {
        if ($usage->getStatus() === CourseAiUsage::STATUS_RESERVED) {
            $usage->setStatus(CourseAiUsage::STATUS_ERROR)->setEstimatedCost(0);
        }
        if ($usage->getId() === null) {
            return;
        }
        $this->connection->update('course_ai_usage', [
            'model' => $usage->getModel(),
            'status' => $usage->getStatus(),
            'input_tokens' => $usage->getInputTokens(),
            'output_tokens' => $usage->getOutputTokens(),
            'estimated_cost' => number_format($usage->getEstimatedCost(), 4, '.', ''),
            'web_searches' => $usage->getWebSearches(),
        ], ['id' => $usage->getId()]);
    }

    /**
     * Regle une demande a laquelle Claude a repondu: ce qu'elle a consomme, son cout reel et son issue
     * (aboutie, declinee, sans resultat). Un seul endroit pour la recherche des produits, le rangement du
     * catalogue et les prix du jour, qui recopiaient chacun ces lignes.
     *
     * @param array{model: string, stopReason?: ?string, inputTokens: int, outputTokens: int, cachedTokens?: int, cacheWriteTokens?: int, webSearches?: int} $response
     * @param bool $hasResult faux quand la reponse ne porte pas le resultat attendu
     *
     * @return float cout reel de la demande, en dollars
     */
    public function settleResponse(CourseAiUsage $usage, array $response, bool $hasResult): float
    {
        $model = (string) $response['model'] !== '' ? (string) $response['model'] : $usage->getModel();
        $cost = CourseAiPricing::cost(['model' => $model] + $response);
        $usage->setModel($model)
            ->setInputTokens((int) $response['inputTokens'] + (int) ($response['cachedTokens'] ?? 0) + (int) ($response['cacheWriteTokens'] ?? 0))
            ->setOutputTokens((int) $response['outputTokens'])
            ->setWebSearches((int) ($response['webSearches'] ?? 0))
            ->setEstimatedCost($cost)
            ->setStatus($hasResult ? CourseAiUsage::STATUS_OK : (($response['stopReason'] ?? null) === 'refusal' ? CourseAiUsage::STATUS_REFUSED : CourseAiUsage::STATUS_ERROR));
        $this->settle($usage);

        return $cost;
    }

    /**
     * Regle une demande qui a echoue. Une demande a plusieurs tours peut echouer apres des tours deja
     * rendus (donc factures): ce qu'ils ont consomme est compte; sinon la reservation est rendue en entier.
     */
    public function settleFailure(CourseAiUsage $usage, CourseAiException $exception): void
    {
        $spent = $exception->spent();
        $usage->setStatus(CourseAiUsage::STATUS_ERROR)->setEstimatedCost(0);
        if ($spent !== []) {
            $spent['model'] = (string) ($spent['model'] ?? '') !== '' ? (string) $spent['model'] : $usage->getModel();
            $usage->setModel($spent['model'])
                ->setInputTokens((int) ($spent['inputTokens'] ?? 0) + (int) ($spent['cachedTokens'] ?? 0) + (int) ($spent['cacheWriteTokens'] ?? 0))
                ->setOutputTokens((int) ($spent['outputTokens'] ?? 0))
                ->setWebSearches((int) ($spent['webSearches'] ?? 0))
                ->setEstimatedCost(CourseAiPricing::cost($spent + ['inputTokens' => 0, 'outputTokens' => 0]));
        }
        $this->settle($usage);
    }

    /**
     * A appeler avant un travail couteux qui precede la demande (masquage de l'image du ticket): il ne
     * sert a rien de le faire quand rien ne peut partir.
     *
     * @throws CourseAiBudgetException
     */
    public function assertOpen(User $user): void
    {
        $limit = $this->limit($user);
        if ($limit === null) {
            throw new CourseAiBudgetException($this->closedMessage($user));
        }
        if ($this->spent($user) >= $limit) {
            throw new CourseAiBudgetException(sprintf('Budget Claude du mois : il ne reste rien sur %s. La demande n\'a pas été lancée.', $this->money($limit)));
        }
    }

    private function closedMessage(User $user): string
    {
        return $this->settings->forUser($user)->isAiPlanAwaitingPayment()
            ? 'Les fonctions de Claude sont fermées : votre palier est en attente de paiement.'
            : 'Les fonctions de Claude sont fermées : choisissez un palier dans Courses > Réglages ; il s\'ouvre dès qu\'il est marqué payé.';
    }

    /** L'utilisateur choisit son palier: il attend alors d'etre paye. A enregistrer par l'appelant. */
    public function choose(User $user, int $plan): bool
    {
        if (!in_array($plan, CourseSettings::AI_PLANS, true)) {
            return false;
        }
        $this->settings->forUser($user)->setAiPlanChosen($plan);

        return true;
    }

    /**
     * Le palier choisi est paye: il devient le palier actif. Point d'entree du futur module de paiement.
     * Un second envoi pour le meme palier ne change rien: la date du paiement reste celle du premier.
     *
     * @return 'paid'|'already'|'none' « none »: le compte n'a choisi aucun palier
     */
    public function markPaid(User $user): string
    {
        $settings = $this->settings->forUser($user);
        if ($settings->getAiPlanChosen() === null) {
            return 'none';
        }
        if ($settings->getAiPlanPaid() === $settings->getAiPlanChosen()) {
            return 'already';
        }
        $settings->setAiPlanPaid($settings->getAiPlanChosen());

        return 'paid';
    }

    /** Retire le palier paye: les fonctions de Claude se referment pour ce compte. */
    public function withdraw(User $user): void
    {
        $this->settings->forUser($user)->setAiPlanPaid(null);
    }

    private function money(float $dollars): string
    {
        return number_format($this->euros($dollars), 2, ',', ' ') . ' €';
    }
}
