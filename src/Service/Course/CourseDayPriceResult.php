<?php

namespace App\Service\Course;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseShoppingList;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Service\BankEncryptionService;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ce qu'une recherche des prix du jour a rendu (App\Service\Course\Ai\CourseDayPriceFinder), jusqu'a la reponse de
 * l'utilisateur. Chaque prix trouve est une ligne du releve des prix, a l'une de ces sources:
 *  - SOURCE_WEB_WAITING: en attente de sa reponse, compte nulle part;
 *  - SOURCE_WEB: accepte, compte partout, le jour ou il a ete trouve seulement (CoursePriceBook);
 *  - SOURCE_WEB_REFUSED: refuse, garde avec sa source, jamais compte.
 * La reponse se change le jour meme, sans nouvelle recherche: un prix refuse peut etre repris, un prix retenu ecarte.
 * SOURCE_WEB_NONE retient une ligne demandee et non trouvee, avec ce que Claude en dit: ce n'est pas un prix.
 *
 * Les lignes d'une recherche partagent leur « originRef »: la liste, puis l'heure de la recherche.
 */
final class CourseDayPriceResult
{
    /** Ce que vaut la confiance annoncee par Claude, en clair (consigne de CourseDayPriceFinder). */
    private const CONFIDENCE = [
        'high' => 'Sûr : page de l\'enseigne, pour ce magasin ou au prix national.',
        'medium' => 'Moins sûr : page de l\'enseigne pour une autre commune, ou catalogue récent.',
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseCatalog $catalog,
        private readonly CourseShoppingListOptimizer $optimizer,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    /**
     * Ouvre une recherche et rend sa reference. Les prix de la precedente restes sans reponse ne seront plus proposes.
     */
    public function open(User $user, CourseShoppingList $list): string
    {
        $this->entityManager->createQuery(sprintf('DELETE FROM %s o WHERE o.user = :user AND o.source = :none AND (o.originRef LIKE :list OR o.observedOn < :today)', CoursePriceObservation::class))
            ->execute(['user' => $user, 'none' => CoursePriceObservation::SOURCE_WEB_NONE, 'list' => $list->getPublicId() . '-%', 'today' => (new \DateTimeImmutable('today'))->format('Y-m-d')]);
        $this->entityManager->createQuery(sprintf('UPDATE %s o SET o.source = :refused WHERE o.user = :user AND o.source = :waiting AND o.originRef LIKE :list', CoursePriceObservation::class))
            ->execute(['user' => $user, 'refused' => CoursePriceObservation::SOURCE_WEB_REFUSED, 'waiting' => CoursePriceObservation::SOURCE_WEB_WAITING, 'list' => $list->getPublicId() . '-%']);

        // Lancee a la main (app:courses:day-prices), la recherche est aussi notee sur la liste.
        if (!$list->isRefreshingPrices()) {
            $list->markPricesRequested();
        }

        // L'heure en millisecondes, treize chiffres: la plus recente est aussi la derniere par ordre alphabetique.
        return $list->getPublicId() . '-' . (int) (microtime(true) * 1000);
    }

    /**
     * $note: ce que Claude dit de ce prix (magasin d'une autre commune, taille voisine...), montre sous le prix avant
     * la reponse.
     */
    public function found(string $search, CoursePriceObservation $price, string $note = ''): void
    {
        if ($note !== '') {
            $price->setEncryptedNote((string) $this->encryption->encrypt(mb_substr($note, 0, 500)));
        }
        $this->entityManager->persist($price->setSource(CoursePriceObservation::SOURCE_WEB_WAITING)->setOrigin(CoursePriceObservation::ORIGIN_DAY_PRICES, $search));
    }

    public function missed(User $user, string $search, CourseStore $store, ?CourseProductGroup $group, ?CourseProduct $product, string $note): void
    {
        $this->entityManager->persist((new CoursePriceObservation())
            ->setUser($user)->setStore($store)->setGroup($group)->setProduct($product)
            ->setSource(CoursePriceObservation::SOURCE_WEB_NONE)
            ->setOrigin(CoursePriceObservation::ORIGIN_DAY_PRICES, $search)
            ->setSourceLabel($note)
            ->setUnitPrice(0));
    }

    /**
     * Ou en est la derniere recherche du jour de cette liste, pour l'ecran; null: aucune aujourd'hui.
     *
     * @return array{search: string, status: string, found: int, kept: int, asked: int}|null status: waiting, accepted (au moins un prix retenu), refused ou empty
     */
    public function status(User $user, CourseShoppingList $list): ?array
    {
        return $this->summary($this->rows($user, $list));
    }

    /**
     * Tout ce que la fenetre du resultat montre: par magasin, chaque ligne trouvee ou non; puis ce que ces prix
     * changent a la liste, compares a la meme liste sans eux.
     *
     * @param list<int>|null $kept les seuls prix a compter dans « effect » (null: ceux retenus, ou tous avant la reponse)
     *
     * @return array<string, mixed>|null
     */
    public function view(User $user, CourseShoppingList $list, ?array $kept = null): ?array
    {
        $rows = $this->rows($user, $list);
        $summary = $this->summary($rows);
        if ($summary === null) {
            return null;
        }
        $shops = [];
        $counts = [];
        foreach ($rows as $row) {
            $store = $row->getStore();
            if ($store === null) {
                continue;
            }
            $name = (string) $this->encryption->decrypt($store->getEncryptedName());
            $shops[$store->getPublicId()] ??= ['id' => $store->getPublicId(), 'name' => $name, 'chain' => CourseChains::fold(CourseChains::of($store, $name)), 'found' => [], 'missed' => []];
            $of = $row->getGroup() !== null ? $row->getGroup()->getEncryptedName() : $row->getProduct()?->getEncryptedName();
            $line = ['id' => (int) $row->getId(), 'name' => $of !== null ? (string) $this->encryption->decrypt($of) : ''];
            if ($row->getSource() === CoursePriceObservation::SOURCE_WEB_NONE) {
                $shops[$store->getPublicId()]['missed'][] = $line + ['note' => (string) $row->getSourceLabel()];
                continue;
            }
            // Ce que l'ecran a coche; sinon ce qui a ete retenu, ou tout tant qu'il n'a pas ete repondu.
            $counts[(int) $row->getId()] = $kept !== null ? in_array((int) $row->getId(), $kept, true) : $row->getSource() !== CoursePriceObservation::SOURCE_WEB_REFUSED;
            $content = $row->getContent();
            $reference = CourseUnits::reference($row->getUnitPrice(), $row->getUnit(), $content);
            $pack = array_filter([
                $row->getUnitCount() !== null ? CourseUnits::quantity($row->getUnitCount(), CourseProduct::UNIT_PIECE) . ' unité' . ($row->getUnitCount() > 1 ? 's' : '') : null,
                $content !== null ? CourseUnits::content($content['quantity'], $content['unit']) : null,
            ]);
            $sold = $row->getUnit() !== CourseProduct::UNIT_PIECE;
            $shops[$store->getPublicId()]['found'][] = $line + [
                'kept' => $row->getSource() !== CoursePriceObservation::SOURCE_WEB_REFUSED,
                'label' => (string) $row->getSourceLabel(),
                'price' => CourseUnits::sold($row->getUnitPrice(), $row->getUnit()),
                'content' => $sold ? 'vendu au ' . (CourseUnits::family($row->getUnit()) === 'volume' ? 'volume' : 'poids') : ($pack !== [] ? implode(' · ', $pack) : 'contenu non indiqué par la page'),
                'measure' => !$sold && $reference !== null ? CourseUnits::price($reference['price'], CourseUnits::label($reference['unit'])) : '',
                'promo' => $row->isDiscounted(),
                'url' => $row->getSourceUrl(),
                'site' => (string) preg_replace('/^www\./', '', (string) parse_url((string) $row->getSourceUrl(), PHP_URL_HOST)),
                'confidence' => self::CONFIDENCE[$row->getConfidence()] ?? '',
                'note' => (string) $this->encryption->decrypt($row->getEncryptedNote()),
            ];
        }

        return $summary + [
            'date' => $rows[0]->getObservedOn()->format('d/m/Y'),
            'shops' => array_values($shops),
            'effect' => in_array(true, $counts, true) ? $this->effect($user, $list, $counts) : null,
        ];
    }

    /**
     * Enregistre la reponse, prix par prix: ceux de $kept comptent aujourd'hui, les autres sont gardes comme refuses.
     * Une reponse deja donnee se change de la meme facon, tant que la journee dure.
     * Null quand c'est fait, sinon la raison, a dire telle quelle.
     *
     * @param list<int>|null $kept identifiants des prix retenus; null: tous; vide: aucun
     */
    public function decide(User $user, CourseShoppingList $list, string $search, ?array $kept): ?string
    {
        $rows = $this->rows($user, $list);
        $summary = $this->summary($rows);
        if ($summary === null || $summary['search'] !== $search) {
            return 'Ces prix ne sont plus proposés : un prix trouvé sur le web ne vaut que le jour même, et une nouvelle recherche remplace la précédente.';
        }
        $found = array_values(array_filter($rows, static fn (CoursePriceObservation $row): bool => $row->getSource() !== CoursePriceObservation::SOURCE_WEB_NONE));
        if ($found === []) {
            return 'Cette recherche n\'a trouvé aucun prix.';
        }
        $kept ??= array_map(static fn (CoursePriceObservation $row): int => (int) $row->getId(), $found);
        if (array_diff($kept, array_map(static fn (CoursePriceObservation $row): int => (int) $row->getId(), $found)) !== []) {
            return 'Un des prix cochés n\'est pas dans cette recherche : rechargez la page.';
        }
        $same = array_filter($found, static fn (CoursePriceObservation $row): bool => ($row->getSource() === CoursePriceObservation::SOURCE_WEB) !== in_array((int) $row->getId(), $kept, true)) === [];
        if ($summary['status'] !== 'waiting' && $same) {
            // La meme reponse envoyee deux fois.
            return null;
        }
        foreach ($found as $row) {
            $row->setSource(in_array((int) $row->getId(), $kept, true) ? CoursePriceObservation::SOURCE_WEB : CoursePriceObservation::SOURCE_WEB_REFUSED);
        }
        $list->touch();
        $this->entityManager->flush();
        $this->catalog->reset();

        return null;
    }

    /** @return list<CoursePriceObservation> les lignes de la derniere recherche du jour */
    private function rows(User $user, CourseShoppingList $list): array
    {
        // Pas de recherche terminee ou en cours aujourd'hui: rien a lire (cet etat est demande a chaque geste).
        $today = new \DateTimeImmutable('today');
        if ($list->getPricesRequestedAt() < $today && $list->getPricesRefreshedAt() < $today) {
            return [];
        }
        /** @var list<CoursePriceObservation> $rows */
        $rows = $this->entityManager->createQuery(sprintf('SELECT o FROM %s o WHERE o.user = :user AND o.origin = :origin AND o.originRef LIKE :list AND o.observedOn = :today ORDER BY o.id', CoursePriceObservation::class))
            ->setParameter('user', $user)
            ->setParameter('origin', CoursePriceObservation::ORIGIN_DAY_PRICES)
            ->setParameter('list', $list->getPublicId() . '-%')
            ->setParameter('today', $today, Types::DATE_IMMUTABLE)
            ->getResult();
        $last = $rows === [] ? '' : max(array_map(static fn (CoursePriceObservation $row): string => (string) $row->getOriginRef(), $rows));

        return array_values(array_filter($rows, static fn (CoursePriceObservation $row): bool => $row->getOriginRef() === $last));
    }

    /**
     * @param list<CoursePriceObservation> $rows
     *
     * @return array{search: string, status: string, found: int, kept: int, asked: int}|null
     */
    private function summary(array $rows): ?array
    {
        if ($rows === []) {
            return null;
        }
        $sources = array_count_values(array_map(static fn (CoursePriceObservation $row): string => $row->getSource(), $rows));

        return [
            'search' => (string) $rows[0]->getOriginRef(),
            'status' => match (true) {
                isset($sources[CoursePriceObservation::SOURCE_WEB_WAITING]) => 'waiting',
                isset($sources[CoursePriceObservation::SOURCE_WEB]) => 'accepted',
                isset($sources[CoursePriceObservation::SOURCE_WEB_REFUSED]) => 'refused',
                default => 'empty',
            },
            'found' => count($rows) - ($sources[CoursePriceObservation::SOURCE_WEB_NONE] ?? 0),
            'kept' => $sources[CoursePriceObservation::SOURCE_WEB] ?? 0,
            'asked' => count($rows),
        ];
    }

    /**
     * La liste sans ces prix, puis avec eux, chacune dans son parcours conseille (memes regles que l'ecran). L'economie
     * d'une ligne est l'ecart, calcule avec ces prix, entre le cout de l'article retenu sans eux dans son magasin et
     * celui de l'article retenu avec eux. Les articles deja pris n'y entrent pas.
     *
     * @param array<int, bool> $counts prix de la recherche, comptes ou non
     *
     * @return array<string, mixed>
     */
    private function effect(User $user, CourseShoppingList $list, array $counts): array
    {
        $before = $this->catalog->assuming(array_map(static fn (): bool => false, $counts), fn (): array => $this->optimizer->plan($user, $list));

        return $this->catalog->assuming($counts, function () use ($user, $list, $before): array {
            $after = $this->optimizer->plan($user, $list);
            $stores = $this->catalog->build($user)['stores'];
            $assign = static fn (array $plan): array => $plan['advised'] > 0 ? $plan['routes'][$plan['advised'] - 1]['assign'] : [];
            $side = static fn (array $price): array => [
                'store' => $stores[$price['storeId']]['name'],
                'chain' => $stores[$price['storeId']]['chainKey'],
                'article' => $price['article'],
                'sold' => $price['sold'],
                'total' => $price['total'],
                'web' => $price['source'] === CoursePriceObservation::SOURCE_WEB,
                'date' => $price['date']->format('d/m/Y'),
            ];
            [$was, $is] = [$assign($before), $assign($after)];
            $old = array_column($before['items'], null, 'id');
            $sums = ['recorded' => 0.0, 'kept' => 0.0, 'after' => 0.0];
            $changes = [];
            foreach ($after['items'] as $line) {
                if ($line['checked']) {
                    continue;
                }
                $from = isset($was[$line['id']]) ? $old[$line['id']]['prices'][$was[$line['id']]] : null;
                $to = isset($is[$line['id']]) ? $line['prices'][$is[$line['id']]] : null;
                if ($from === null && $to === null) {
                    continue;
                }
                $row = ['id' => $line['id'], 'name' => $line['name'], 'quantity' => $line['quantityText'], 'before' => $from !== null ? $side($from) : null, 'after' => $to !== null ? $side($to) : null, 'kept' => null, 'saving' => null];
                if ($from === null || $to === null) {
                    $changes[] = ['kind' => $to !== null ? 'new' : 'lost'] + $row;
                    continue;
                }
                $kept = $this->optimizer->articleTotal($user, $line['item'], $from['articleId'], $from['storeId']) ?? $from['total'];
                $sums['recorded'] += $from['total'];
                $sums['kept'] += $kept;
                $sums['after'] += $to['total'];
                $kind = match (true) {
                    $from['storeId'] !== $to['storeId'] => 'store',
                    [$from['articleId'], $from['article']] !== [$to['articleId'], $to['article']] => 'article',
                    abs($from['total'] - $to['total']) >= 0.005 => 'price',
                    default => null,
                };
                if ($kind !== null) {
                    $changes[] = ['kind' => $kind, 'kept' => CourseUnits::cents($kept), 'saving' => CourseUnits::cents($kept - $to['total'])] + $row;
                }
            }
            $names = static fn (array $plan): array => $plan['advised'] > 0 ? array_map(static fn (array $row): string => $row['store']['name'], $plan['routes'][$plan['advised'] - 1]['stores']) : [];

            return [
                'changes' => $changes,
                'recorded' => CourseUnits::cents($sums['recorded']),
                'kept' => CourseUnits::cents($sums['kept']),
                'after' => CourseUnits::cents($sums['after']),
                'saving' => CourseUnits::cents($sums['kept'] - $sums['after']),
                'storesBefore' => $names($before),
                'storesAfter' => $names($after),
            ];
        });
    }
}
