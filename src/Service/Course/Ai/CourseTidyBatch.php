<?php

namespace App\Service\Course\Ai;

use App\Entity\CourseAiUsage;
use App\Entity\CourseCategory;
use App\Entity\CourseSettings;
use App\Entity\CourseTidyRequest;
use App\Entity\CourseTidyRun;
use App\Entity\User;
use App\Repository\CourseSettingsRepository;
use App\Repository\CourseTidyRunRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseQueue;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Le rangement complet du catalogue, confie a Claude par lot: le resultat arrive plus tard (sous une heure le plus
 * souvent, 24 h au plus) et chaque demande coute moitie prix. Les rangements courants, apres un ticket, restent
 * immediats (CourseCatalogueTidier::tidy()).
 *
 *  - start() prepare une demande par famille et envoie le premier lot;
 *  - advance(), appele toutes les cinq minutes (app:courses:read) ou a l'ouverture du Journal de Claude, reprend les
 *    lots termines, applique leurs reponses par le chemin d'un rangement immediat, et envoie la suite;
 *  - une grande famille part en plusieurs morceaux, dans des lots successifs: chaque morceau recoit les types de
 *    produit rendus par les precedents. Envoyes ensemble, ils nommeraient le meme type de plusieurs facons;
 *  - les lots n'ont pas de modele de repli: une demande declinee repart une fois, au lot suivant, a un autre modele
 *    permis.
 *
 * Rien n'est renvoye d'office en cas d'incertitude: une demande dont l'envoi n'est pas confirme garde sa somme
 * reservee. Un envoi refuse avant tout traitement (service sature, connexion jamais etablie) est refait au passage
 * suivant, MAX_TRIES fois au plus.
 */
final class CourseTidyBatch
{
    /** Refus qu'un autre modele ne doit pas reprendre. */
    private const FINAL_REFUSALS = ['reasoning_extraction', 'general_harms'];
    /** Majorant des jetons d'un type de produit rappele a la demande suivante (nom et unite de comparaison). */
    private const TYPE_TOKENS = 60;
    /** Duree de conservation des resultats d'un lot par Anthropic: 29 jours. */
    private const RESULTS_KEPT = '-29 days';
    /**
     * Envois refuses de suite (service sature, connexion jamais etablie) avant d'abandonner: une heure, a un passage
     * toutes les cinq minutes.
     */
    private const MAX_TRIES = 12;

    /** @var list<string> */
    private array $errors = [];

    public function __construct(
        private readonly CourseAiBatchClientInterface $client,
        private readonly CourseCatalogueTidier $tidier,
        private readonly CourseCatalog $catalog,
        private readonly CourseTidyRunRepository $runs,
        private readonly CourseSettingsRepository $settings,
        private readonly CourseAiBudget $budget,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseQueue $queue,
    ) {
    }

    /** @return list<string> ce qui n'a pas pu etre fait au dernier appel */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * @param list<string>|null $onlyFamilies noms des familles a ranger (toutes par defaut)
     *
     * @param float|null $announced estimation haute acceptee par l'utilisateur, en dollars: rien ne part si elle est depassee
     *
     * @throws CourseAiException quand rien ne peut partir
     */
    public function start(User $user, ?array $onlyFamilies = null, ?string $model = null, ?float $announced = null): CourseTidyRun
    {
        $this->errors = [];
        if (!$this->client->isConfigured()) {
            throw new CourseAiException('Le rangement par Claude n\'est pas configuré : la variable CLAUDE_API_KEY est vide.');
        }
        $this->budget->assertOpen($user);
        $lock = $this->queue->taskLock('tidy_batch_' . (int) $user->getId());
        $busy = 'Un rangement complet est déjà en cours : attendez son résultat, ou annulez-le dans Courses, Journal de Claude.';
        if (!$lock->acquire()) {
            throw new CourseAiException($busy);
        }
        try {
            if ($this->runs->findOpen($user) !== null) {
                throw new CourseAiException($busy);
            }
            $plan = $this->tidier->plan($user, $onlyFamilies);
            if ($plan === []) {
                throw new CourseAiException('Aucun article à ranger dans ces familles.');
            }
            $model = isset(CourseSettings::AI_MODELS[(string) $model]) ? (string) $model : $this->settings->forUser($user)->getProductAiModel();
            if ($announced !== null && $this->measure($user, $plan, $model)['max'] > $announced + 0.00005) {
                throw new CourseAiException('Le catalogue ou le modèle a changé, et l\'estimation a augmenté : relisez-la, puis relancez.');
            }
            $run = new CourseTidyRun($user);
            foreach ($plan as ['category' => $category, 'parts' => $parts]) {
                foreach ($parts as $index => $products) {
                    new CourseTidyRequest($run, $category, $index + 1, count($parts), $products, $model);
                }
            }
            $this->entityManager->persist($run);
            $this->entityManager->flush();
            $this->send($run);
            $this->close($run);

            return $run;
        } finally {
            $lock->release();
        }
    }

    /**
     * Ce qu'un rangement complet demanderait, sans rien lancer ni rien ecrire.
     *
     * @return array{problem: ?string, model: string, max: float, requests: int, families: int, articles: int, remaining: float} problem: pourquoi il ne peut pas partir; max: estimation haute, en dollars, au centime superieur
     */
    public function offer(User $user): array
    {
        $model = $this->settings->forUser($user)->getProductAiModel();
        $budget = $this->budget->status($user);
        $offer = ['problem' => null, 'model' => CourseSettings::AI_MODELS[$model] ?? $model, 'max' => 0.0, 'requests' => 0, 'families' => 0, 'articles' => 0, 'remaining' => $budget['remaining']];
        if (!$this->client->isConfigured()) {
            return ['problem' => 'Claude n\'est pas configuré sur ce serveur.'] + $offer;
        }
        if (!$budget['open']) {
            return ['problem' => $budget['limit'] === null ? 'Aucun budget Claude n\'est actif sur votre compte.' : 'Votre budget Claude du mois est épuisé.'] + $offer;
        }
        $plan = $this->tidier->plan($user, null, false);
        if ($plan === []) {
            return ['problem' => 'Aucun article à ranger : il faut des articles dans une famille qui a des sous-catégories.'] + $offer;
        }

        return $this->measure($user, $plan, $model) + $offer;
    }

    /**
     * @param list<array{category: CourseCategory, parts: non-empty-list<list<int>>}> $plan
     *
     * @return array{max: float, requests: int, families: int, articles: int}
     */
    private function measure(User $user, array $plan, string $model): array
    {
        $total = ['max' => 0.0, 'requests' => 0, 'families' => count($plan), 'articles' => 0];
        foreach ($plan as ['category' => $category, 'parts' => $parts]) {
            $before = 0;
            foreach ($parts as $products) {
                // Les types rendus par les morceaux precedents s'ajoutent a la demande: au pire, un par article.
                $total['max'] += (float) ($this->tidier->batchRequest($user, $category, $products, [], $model)['estimate'] ?? 0)
                    + CourseAiPricing::batchCeiling($model, $before * self::TYPE_TOKENS, 0);
                $before += count($products);
                ++$total['requests'];
            }
            $total['articles'] += $before;
        }
        $total['max'] = ceil(round($total['max'] * 100, 4)) / 100;

        return $total;
    }

    /**
     * Fait avancer tous les rangements en cours.
     *
     * @return int nombre de reponses appliquees
     */
    public function advanceAll(): int
    {
        $this->errors = [];
        $applied = 0;
        foreach (array_map(static fn (CourseTidyRun $run): int => (int) $run->getId(), $this->runs->findAllOpen()) as $id) {
            // Relu a chaque fois: une erreur sur un rangement vide la memoire de travail.
            $run = $this->runs->find($id);
            if ($run instanceof CourseTidyRun) {
                try {
                    $applied += $this->advance($run);
                } catch (\RuntimeException $exception) {
                    if (!$this->entityManager->isOpen()) {
                        throw $exception;
                    }
                    $this->errors[] = $exception instanceof CourseAiException ? $exception->getMessage() : 'Erreur inattendue du serveur (' . $exception::class . ') : ce rangement sera repris au passage suivant.';
                }
            }
        }

        return $applied;
    }

    /** Reprend ce qui est revenu d'Anthropic, envoie la suite, et termine le rangement s'il n'attend plus rien. */
    public function advance(CourseTidyRun $run): int
    {
        $lock = $this->queue->taskLock('tidy_batch_' . (int) $run->getUser()->getId());
        if (!$lock->acquire()) {
            return 0;
        }
        try {
            // Un autre passage a pu avancer pendant l'attente du verrou.
            $this->entityManager->refresh($run);
            foreach ($run->getRequests() as $request) {
                $this->entityManager->refresh($request);
            }
            if (!$run->isOpen()) {
                return 0;
            }
            foreach ($this->only($run, CourseTidyRequest::STATUS_SENDING) as $request) {
                $this->lose($request, 'L\'envoi a été interrompu sur cette machine : la demande est peut-être partie. Elle n\'est pas refaite d\'office.');
            }
            $applied = $this->collect($run);
            if ($run->getStatus() === CourseTidyRun::STATUS_WAITING) {
                $this->send($run);
            }
            $run->markChecked();
            $this->close($run);

            return $applied;
        } finally {
            $lock->release();
        }
    }

    /**
     * Arrete un rangement: ce qui n'est pas parti ne part plus, et l'arret des lots en cours est demande. Ce
     * qu'Anthropic finit quand meme est facture: c'est applique, comme le reste, et s'annule au journal.
     *
     * @return int demandes deja parties dont l'arret n'a pas pu etre demande: elles iront a leur terme
     *
     * @throws CourseAiException quand aucun lot n'a pu etre arrete: rien n'est change
     */
    public function cancel(CourseTidyRun $run): int
    {
        $lock = $this->queue->taskLock('tidy_batch_' . (int) $run->getUser()->getId());
        if (!$lock->acquire()) {
            throw new CourseAiException('Ce rangement est en train d\'avancer : réessayez dans un instant.');
        }
        try {
            $this->entityManager->refresh($run);
            foreach ($run->getRequests() as $request) {
                $this->entityManager->refresh($request);
            }
            if (!$run->isOpen()) {
                return 0;
            }
            $kept = 0;
            $stopped = false;
            $failure = null;
            // Chaque lot est essaye: un echec sur l'un n'empeche pas d'arreter les autres.
            foreach ($this->batches($run) as $batchId => $requests) {
                try {
                    $this->client->cancel((string) $batchId);
                    $stopped = true;
                } catch (CourseAiException $exception) {
                    $failure ??= $exception;
                    $kept += count($requests);
                }
            }
            if ($failure !== null && !$stopped) {
                throw $failure;
            }
            $run->cancel();
            foreach ($this->only($run, CourseTidyRequest::STATUS_PLANNED) as $request) {
                $request->settle(CourseTidyRequest::STATUS_CANCELLED);
            }
            $this->close($run);

            return $kept;
        } finally {
            $lock->release();
        }
    }

    /**
     * Le dernier rangement par lot du compte, pour l'ecran.
     *
     * @return array{id: string, open: bool, cancelling: bool, cancelled: bool, startedAt: \DateTimeImmutable, sentAt: ?\DateTimeImmutable, checkedAt: ?\DateTimeImmutable, endedAt: ?\DateTimeImmutable, paid: float, unknown: float, done: int, total: int, families: array{done: int, partial: int, total: int}, successive: bool, requests: list<array{family: string, part: int, parts: int, state: string, tone: string, detail: ?string, sentAt: ?\DateTimeImmutable, paid: float, counted: ?float}>, notes: list<string>}|null
     */
    public function latest(User $user): ?array
    {
        $run = $this->runs->findLatest($user, 1)[0] ?? null;
        if ($run === null) {
            return null;
        }
        $rows = [];
        $notes = [];
        $families = [];
        $view = ['paid' => 0.0, 'unknown' => 0.0, 'done' => 0, 'sentAt' => null, 'successive' => false];
        foreach ($run->getRequests() as $request) {
            $status = $request->getStatus();
            [$state, $tone] = match ($status) {
                CourseTidyRequest::STATUS_PLANNED => ['pas encore envoyée', 'waiting'],
                CourseTidyRequest::STATUS_SENDING => ['envoi en cours', 'waiting'],
                CourseTidyRequest::STATUS_SENT => ['en attente de Claude', 'waiting'],
                CourseTidyRequest::STATUS_APPLIED => ['rangée', 'done'],
                CourseTidyRequest::STATUS_REFUSED => ['déclinée par Claude', 'failed'],
                CourseTidyRequest::STATUS_EXPIRED => ['expirée', 'failed'],
                CourseTidyRequest::STATUS_CANCELLED => ['annulée', 'cancelled'],
                CourseTidyRequest::STATUS_LOST => ['sans réponse', 'failed'],
                default => ['échouée', 'failed'],
            };
            $detail = $request->getError();
            if ($status === CourseTidyRequest::STATUS_PLANNED) {
                $detail = match (true) {
                    $request->isResent() => 'Déclinée par le premier modèle : elle repart au prochain envoi, à un autre.',
                    !$this->ready($run, $request) => 'Attend la partie précédente, dont elle reprend les types de produit.',
                    ($run->getSummary()['tries'] ?? 0) > 0 => sprintf('Claude n\'a pas pu la recevoir (service saturé, limite du compte ou réseau) : elle repart d\'elle-même au prochain passage. Envois refusés de suite : %d ; abandon au %dᵉ.', $run->getSummary()['tries'], self::MAX_TRIES),
                    default => 'Partira au prochain envoi, dès que votre budget Claude le permet.',
                };
            } elseif ($request->isResent()) {
                $detail = trim(sprintf('Déclinée par le premier modèle, renvoyée à %s. ', CourseSettings::AI_MODELS[$request->getModel()] ?? $request->getModel()) . $detail);
            }
            $counted = $status === CourseTidyRequest::STATUS_LOST ? $request->getAiUsage()?->getEstimatedCost() : null;
            $rows[] = ['family' => $request->getCategory()?->getName() ?? 'Famille supprimée', 'part' => $request->getPart(), 'parts' => $request->getParts(), 'state' => $state, 'tone' => $tone, 'detail' => $detail, 'sentAt' => $request->getSentAt(), 'paid' => $request->getPaid(), 'counted' => $counted];
            $key = $request->getCategory()?->getId() ?? 'r' . $request->getId();
            $families[$key][] = $status === CourseTidyRequest::STATUS_APPLIED;
            $view['paid'] = round($view['paid'] + $request->getPaid(), 4);
            $view['unknown'] = round($view['unknown'] + (float) $counted, 4);
            $view['done'] += $status === CourseTidyRequest::STATUS_APPLIED ? 1 : 0;
            $view['successive'] = $view['successive'] || $request->getParts() > 1;
            $view['sentAt'] = max($view['sentAt'], $request->getSentAt());
            array_push($notes, ...$this->read($request->getEncryptedNotes()));
        }

        return $view + [
            'id' => $run->getPublicId(),
            'open' => $run->isOpen(),
            'cancelling' => $run->getStatus() === CourseTidyRun::STATUS_CANCELLING,
            'cancelled' => $run->getStatus() === CourseTidyRun::STATUS_CANCELLED,
            'startedAt' => $run->getCreatedAt(),
            'checkedAt' => $run->getCheckedAt(),
            'endedAt' => $run->getEndedAt(),
            'total' => count($rows),
            'families' => [
                'done' => count(array_filter($families, static fn (array $parts): bool => !in_array(false, $parts, true))),
                'partial' => count(array_filter($families, static fn (array $parts): bool => in_array(true, $parts, true) && in_array(false, $parts, true))),
                'total' => count($families),
            ],
            'requests' => $rows,
            'notes' => $notes,
        ];
    }

    public function open(User $user): ?CourseTidyRun
    {
        return $this->runs->findOpen($user);
    }

    /**
     * Reprend les lots termines.
     *
     * @return int nombre de reponses appliquees
     */
    private function collect(CourseTidyRun $run): int
    {
        $applied = 0;
        $opened = false;
        foreach ($this->batches($run) as $batchId => $requests) {
            $batchId = (string) $batchId;
            try {
                $ended = $this->client->ended($batchId);
                if ($ended === false) {
                    continue;
                }
                if ($ended === null || $requests[0]->getSentAt() < new \DateTimeImmutable(self::RESULTS_KEPT)) {
                    foreach ($requests as $request) {
                        $this->lose($request, 'Anthropic ne garde plus le résultat de cette demande.');
                    }
                    continue;
                }
                $waiting = [];
                foreach ($requests as $request) {
                    $waiting[$request->getPublicId()] = $request;
                }
                foreach ($this->client->results($batchId) as $id => $result) {
                    $request = $waiting[$id] ?? null;
                    if ($request === null) {
                        continue;
                    }
                    unset($waiting[$id]);
                    if (!$opened) {
                        $this->tidier->openBatch($run->getUser(), (int) ($run->getSummary()['calls'] ?? 0) === 0);
                        $opened = true;
                    }
                    try {
                        $applied += $this->take($run, $request, $result) ? 1 : 0;
                    } catch (\Throwable $exception) {
                        $this->giveUp($request, $exception);
                    }
                }
                foreach ($waiting as $request) {
                    $this->lose($request, 'Le lot est terminé, mais il ne porte pas la réponse à cette demande.');
                }
            } catch (CourseAiException $exception) {
                // Rien n'est perdu: le lot est relu au passage suivant.
                $this->errors[] = $exception->getMessage();
            }
        }

        return $applied;
    }

    /**
     * Une reponse: ce qu'elle a coute est regle, puis elle est appliquee.
     *
     * @param array{type: string, response?: array{result: ?array<string, mixed>, model: string, stopReason: ?string, category: ?string, billed: bool, inputTokens: int, cachedTokens: int, cacheWriteTokens: int, outputTokens: int}, error?: string} $answer
     *
     * @return bool vrai quand elle est appliquee
     */
    private function take(CourseTidyRun $run, CourseTidyRequest $request, array $answer): bool
    {
        $usage = $request->getAiUsage();
        $response = $answer['response'] ?? null;
        if ($answer['type'] !== 'succeeded' || $response === null) {
            if ($usage !== null) {
                $this->budget->settleUnbilled($usage);
            }
            match ($answer['type']) {
                'expired' => $request->settle(CourseTidyRequest::STATUS_EXPIRED, 'Anthropic ne l\'a pas traitée en 24 h. Non facturée.'),
                'canceled' => $request->settle(CourseTidyRequest::STATUS_CANCELLED),
                default => $request->settle(CourseTidyRequest::STATUS_FAILED, $answer['error'] ?? 'Anthropic a refusé la demande. Non facturé.'),
            };
            $this->entityManager->flush();

            return false;
        }
        $result = is_array($response['result']['articles'] ?? null) ? $response['result'] : null;
        $cost = $usage !== null ? $this->budget->settleResponse($usage, $response, $result !== null) : 0.0;
        $summary = $run->getSummary() + CourseCatalogueTidier::EMPTY;
        ++$summary['calls'];
        $summary['inputTokens'] += $response['inputTokens'] + $response['cachedTokens'] + $response['cacheWriteTokens'];
        $summary['outputTokens'] += $response['outputTokens'];
        $summary['cost'] = round($summary['cost'] + $cost, 4);
        $category = $request->getCategory();
        $done = $result !== null && $category !== null ? $this->tidier->applyBatch($run->getUser(), $category, $request->getProducts(), $result, $summary) : null;
        // Compte et classe apres l'application: interrompue avant, elle est simplement reprise au passage suivant.
        $request->pay($cost);
        if ($done !== null) {
            $summary['families'] += $request->getPart() === 1 ? 1 : 0;
            $request->settle(CourseTidyRequest::STATUS_APPLIED);
            $request->setEncryptedTypes($this->hide($done['types']))->setEncryptedNotes($this->hide($done['notes']));
        } elseif ($result !== null) {
            $request->settle(CourseTidyRequest::STATUS_FAILED, 'La famille a été supprimée depuis l\'envoi.');
        } elseif ($response['stopReason'] === 'refusal') {
            $other = AnthropicGateway::resendModel($request->getModel());
            if (!$request->isResent() && $other !== null && !in_array($response['category'], self::FINAL_REFUSALS, true) && $run->getStatus() === CourseTidyRun::STATUS_WAITING) {
                $request->resend($other);
            } else {
                $request->settle(CourseTidyRequest::STATUS_REFUSED);
            }
        } else {
            $request->settle(CourseTidyRequest::STATUS_FAILED, $response['stopReason'] === 'max_tokens' ? 'La réponse de Claude a été coupée.' : 'Claude n\'a pas rendu de résultat.');
        }
        $run->setSummary($summary);
        $this->entityManager->flush();

        return $done !== null;
    }

    /** Envoie dans un seul lot tout ce qui peut partir. */
    private function send(CourseTidyRun $run): void
    {
        $user = $run->getUser();
        $ready = array_values(array_filter($this->only($run, CourseTidyRequest::STATUS_PLANNED), fn (CourseTidyRequest $request): bool => $this->ready($run, $request)));
        $batch = [];
        $short = null;
        $this->catalog->reset();
        foreach ($ready as $request) {
            $category = $request->getCategory();
            $question = $category !== null ? $this->tidier->batchRequest($user, $category, $request->getProducts(), $this->prior($run, $request), $request->getModel()) : null;
            if ($question === null) {
                $request->settle(CourseTidyRequest::STATUS_CANCELLED, 'Plus aucun article à ranger ici.');
                continue;
            }
            try {
                $usage = $this->budget->reserve($user, $request->getModel(), CourseAiUsage::PURPOSE_TIDY, CourseAiUsage::TRIGGER_MANUAL, $question['estimate'], count($question['products']), null, true);
            } catch (CourseAiBudgetException $exception) {
                // Les suivantes peuvent etre plus petites; celle-ci attend que les sommes reservees soient reglees.
                $short ??= $exception->getMessage();
                continue;
            }
            $request->sending($question['products'], $usage);
            $batch[] = ['request' => $request, 'body' => ['id' => $request->getPublicId()] + $question['request']];
        }
        $this->entityManager->flush();
        if ($batch !== []) {
            try {
                $batchId = $this->client->submit(array_column($batch, 'body'));
                foreach ($batch as ['request' => $request]) {
                    $request->sent($batchId);
                }
                $run->setSummary(array_diff_key($run->getSummary(), ['tries' => true]));
            } catch (CourseAiException $exception) {
                $tries = (int) ($run->getSummary()['tries'] ?? 0) + 1;
                if ($exception->isPassing() && $tries < self::MAX_TRIES) {
                    $run->setSummary(['tries' => $tries] + $run->getSummary());
                    foreach ($batch as ['request' => $request]) {
                        if ($request->getAiUsage() !== null) {
                            $this->budget->settleUnbilled($request->getAiUsage());
                        }
                        $request->postpone();
                    }
                    $this->errors[] = 'Claude n\'a pas pu recevoir les demandes (service saturé, limite du compte ou réseau). Rien n\'est facturé : l\'application réessaie d\'elle-même au prochain passage.';
                    $this->entityManager->flush();

                    return;
                }
                $this->errors[] = $exception->getMessage();
                foreach ($batch as ['request' => $request]) {
                    if ($exception->isUnanswered()) {
                        $this->lose($request, $exception->getMessage());
                        continue;
                    }
                    if ($request->getAiUsage() !== null) {
                        $this->budget->settleUnbilled($request->getAiUsage());
                    }
                    $request->settle(CourseTidyRequest::STATUS_FAILED, $exception->getMessage());
                }
            }
            $this->entityManager->flush();
        }
        // Rien n'est en route: aucune somme ne sera rendue, le budget ne suffira pas ce mois-ci.
        if ($short !== null && $this->only($run, CourseTidyRequest::STATUS_SENT) === []) {
            foreach ($ready as $request) {
                if ($request->getStatus() === CourseTidyRequest::STATUS_PLANNED) {
                    $request->settle(CourseTidyRequest::STATUS_FAILED, $short);
                }
            }
            $this->errors[] = $short;
            $this->entityManager->flush();
        }
    }

    /** Termine le rangement quand plus aucune demande n'attend. */
    private function close(CourseTidyRun $run): void
    {
        foreach ($run->getRequests() as $request) {
            if (!$request->isSettled()) {
                $this->entityManager->flush();

                return;
            }
        }
        if ($this->only($run, CourseTidyRequest::STATUS_APPLIED) !== []) {
            $finish = $this->tidier->finish($run->getUser());
            $run->setSummary(['articlesMerged' => $finish['merged'], 'proposed' => $finish['proposed']] + $run->getSummary());
        }
        $run->end();
        $this->entityManager->flush();
    }

    /**
     * Vrai quand le morceau precedent de la famille est regle, bien ou mal: ses types, s'il en a rendu, sont connus.
     */
    private function ready(CourseTidyRun $run, CourseTidyRequest $request): bool
    {
        foreach ($run->getRequests() as $other) {
            if ($other->getCategory() === $request->getCategory() && $other->getPart() < $request->getPart() && !$other->isSettled()) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, array{name: string, unit: string}> types rendus par les morceaux precedents de la famille */
    private function prior(CourseTidyRun $run, CourseTidyRequest $request): array
    {
        $prior = [];
        foreach ($run->getRequests() as $other) {
            if ($other->getCategory() === $request->getCategory() && $other->getPart() < $request->getPart()) {
                $prior += $this->read($other->getEncryptedTypes());
            }
        }

        return $prior;
    }

    /** La demande a pu etre facturee sans que sa reponse soit lisible: sa somme reservee reste comptee. */
    private function lose(CourseTidyRequest $request, string $why): void
    {
        if ($request->getAiUsage() !== null) {
            $this->budget->settle($request->getAiUsage());
        }
        $request->settle(CourseTidyRequest::STATUS_LOST, $why);
        $this->entityManager->flush();
    }

    /**
     * Une reponse qui fait echouer son application n'est pas reprise sans fin: elle est payee, et signalee. Le passage
     * s'arrete la; le suivant reprend les autres reponses.
     */
    private function giveUp(CourseTidyRequest $request, \Throwable $exception): never
    {
        if ($this->entityManager->isOpen()) {
            // Rien de ce que cette reponse avait commence sans l'enregistrer n'est garde.
            $this->entityManager->clear();
            $again = $this->entityManager->find(CourseTidyRequest::class, $request->getId());
            if ($again instanceof CourseTidyRequest) {
                $again->pay((float) $again->getAiUsage()?->getEstimatedCost());
                $again->settle(CourseTidyRequest::STATUS_FAILED, 'Une erreur inattendue a empêché d\'appliquer la réponse en entier.');
                $this->entityManager->flush();
            }
        }
        throw new \RuntimeException('Application d\'une réponse du rangement par lot : ' . $exception->getMessage(), 0, $exception);
    }

    /** @return list<CourseTidyRequest> */
    private function only(CourseTidyRun $run, string $status): array
    {
        return array_values($run->getRequests()->filter(static fn (CourseTidyRequest $request): bool => $request->getStatus() === $status)->toArray());
    }

    /** @return array<string, non-empty-list<CourseTidyRequest>> demandes en route, par lot */
    private function batches(CourseTidyRun $run): array
    {
        $batches = [];
        foreach ($this->only($run, CourseTidyRequest::STATUS_SENT) as $request) {
            $batches[(string) $request->getBatchId()][] = $request;
        }

        return $batches;
    }

    /** @param array<array-key, mixed> $value */
    private function hide(array $value): ?string
    {
        return $value !== [] ? $this->encryption->encrypt((string) json_encode($value, JSON_UNESCAPED_UNICODE)) : null;
    }

    /** @return array<array-key, mixed> */
    private function read(?string $hidden): array
    {
        $value = $hidden !== null ? json_decode((string) $this->encryption->decrypt($hidden), true) : null;

        return is_array($value) ? $value : [];
    }
}
