<?php

namespace App\Service\Course;

use App\Entity\CourseAuditLog;
use App\Entity\CourseProduct;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CourseStoreRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Prix vu en rayon ou etiquette photographiee pour un article, ou dans un magasin, que l'appareil connaissait encore et
 * qui n'est plus en service a la reception.
 *
 * Un article reuni a un autre: le prix va a l'article garde, au bout de la suite des reunions. Sinon, la raison du refus.
 */
final class CourseMergedArticle
{
    private const ACTION_STORE_MERGE = 'courses.store.merge';

    public function __construct(
        private readonly CourseTypeSuccession $succession,
        private readonly CourseProductManager $products,
        private readonly CourseArticles $articles,
        private readonly CourseStoreRepository $stores,
        private readonly CourseStoreManager $storeManager,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return array{product: ?CourseProduct, moved: ?string, own: ?array{quantity: ?float, unit: ?string, count: ?float, sold: string}, problem: ?string}
     *     product: l'article a utiliser; moved: la reunion, en une phrase sans point; own: ce que le prix garde de
     *     l'article demande (CourseProductManager::ownContent()); problem: pourquoi aucun article ne convient, sans point
     */
    public function article(User $user, ?CourseProduct $product): array
    {
        $answer = ['product' => null, 'moved' => null, 'own' => null, 'problem' => null];
        if ($product === null) {
            return ['problem' => 'Cet article n\'existe plus'] + $answer;
        }
        if (!$product->isArchived()) {
            return ['product' => $product] + $answer;
        }
        $name = $this->articles->label($product);
        ['product' => $last, 'deleted' => $deleted] = $this->succession->last($user, $product);
        if ($last === $product) {
            return ['problem' => sprintf($deleted ? 'L\'article « %s » a été réuni à un autre, supprimé depuis' : 'L\'article « %s » a été archivé entre-temps', $name)] + $answer;
        }
        $kept = $this->articles->label($last);
        if ($last->isArchived()) {
            return ['problem' => sprintf($deleted ? 'L\'article « %s » a été réuni à « %s », puis à un autre, supprimé depuis' : 'L\'article « %s » a été réuni à « %s », archivé depuis', $name, $kept)] + $answer;
        }

        return ['product' => $last, 'moved' => sprintf('L\'article « %s » a été réuni à « %s » entre-temps', $name, $kept), 'own' => $this->products->ownContent($product, $last)] + $answer;
    }

    /**
     * @param mixed $publicId identifiant recu
     *
     * @return array{store: ?CourseStore, moved: ?string, problem: ?string} comme article(), pour un magasin
     */
    public function store(User $user, mixed $publicId): array
    {
        $store = is_string($publicId) ? $this->stores->findOneForUserByPublicId($user, $publicId) : null;
        $answer = ['store' => null, 'moved' => null, 'problem' => null];
        if ($store === null) {
            return ['problem' => 'Ce magasin n\'existe plus'] + $answer;
        }
        $last = $store;
        for ($step = 0; $step < 10 && $last->isArchived() && ($next = $this->keptStore($user, $last)) !== null; ++$step) {
            $last = $next;
        }
        [$name, $kept] = [$this->storeManager->name($store), $this->storeManager->name($last)];

        return match (true) {
            !$last->isArchived() => ['store' => $last, 'moved' => $last !== $store ? sprintf('Le magasin « %s » a été réuni à « %s » entre-temps', $name, $kept) : null] + $answer,
            $last === $store => ['problem' => sprintf('Le magasin « %s » a été archivé entre-temps', $name)] + $answer,
            default => ['problem' => sprintf('Le magasin « %s » a été réuni à « %s », archivé depuis', $name, $kept)] + $answer,
        };
    }

    /** Le magasin auquel celui-ci a ete reuni, d'apres le journal des actions, ou null. */
    private function keptStore(User $user, CourseStore $store): ?CourseStore
    {
        foreach ($this->entityManager->createQuery(sprintf('SELECT a.entityPublicId, a.context FROM %s a WHERE a.user = :user AND a.action = :action AND a.context LIKE :merged ORDER BY a.id DESC', CourseAuditLog::class))
            ->setParameter('user', $user)->setParameter('action', self::ACTION_STORE_MERGE)->setParameter('merged', '%' . $store->getPublicId() . '%')->getArrayResult() as $row) {
            $kept = ($row['context']['merged'] ?? null) === $store->getPublicId() ? $this->stores->findOneForUserByPublicId($user, (string) $row['entityPublicId']) : null;
            if ($kept !== null) {
                return $kept;
            }
        }

        return null;
    }

    /** Les reunions trouvees par article() et store(), en une phrase sans point; null: aucune. */
    public static function said(?string $article, ?string $store): ?string
    {
        return $article !== null && $store !== null ? $article . ', et ' . lcfirst($store) : $article ?? $store;
    }

    /**
     * « 6 × 1,15 l »: le contenu que garde un prix note pour un article reuni; vide s'il a celui de l'article garde.
     *
     * @param array<string, mixed>|null $own
     */
    public static function contentText(?array $own): string
    {
        return $own !== null ? CourseUnits::pack($own['count'] ?? null, $own['quantity'] ?? null, $own['unit'] ?? null) : '';
    }
}
