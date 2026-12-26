<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\User;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Les articles du catalogue tels que le choix d'un article les montre (relecture d'un ticket, correction
 * d'une ligne, rapprochements proposes): le type de produit en clair, l'article « Marque · précision ·
 * contenu », les enseignes ou il a ete achete avec son dernier prix, sa photo, et, en second, les libelles
 * lus sur les tickets (la recherche les lit aussi). Un seul jeu de donnees par page, charge a la demande.
 */
final class CourseArticlePicker implements ResetInterface
{
    /** @var array<int, array{articles: list<array<string, mixed>>, types: list<array<string, mixed>>}> */
    private array $built = [];

    public function __construct(
        private readonly CourseCatalog $catalog,
        private readonly CourseProductManager $productManager,
        private readonly CourseArticles $articles,
    ) {
    }

    /**
     * L'ouvrier de la file garde les services d'un travail a l'autre, mais pas les entites: rien de lu avant ne sert
     * apres.
     */
    public function reset(): void
    {
        $this->built = [];
    }

    /**
     * @return array{articles: list<array<string, mixed>>, types: list<array<string, mixed>>}
     */
    public function data(User $user): array
    {
        $userId = (int) $user->getId();
        if (isset($this->built[$userId])) {
            return $this->built[$userId];
        }
        $catalog = $this->catalog->build($user);
        $articles = [];
        $types = [];
        foreach ($catalog['entries'] as $entry) {
            if ($entry['named']) {
                $types[] = ['id' => $entry['group']->getPublicId(), 'name' => $entry['name'], 'family' => $entry['familyName'], 'unit' => $entry['unitLabel'], 'count' => count($entry['articles']), 'usual' => $entry['usual']];
            }
            foreach ($entry['articles'] as $article) {
                // Prix dans chaque enseigne: une offre valable, sinon le prix le plus recent de ses magasins.
                $chains = [];
                foreach ($article['prices'] as $storeId => $price) {
                    $chainKey = $catalog['stores'][$storeId]['chainKey'];
                    if (!isset($chains[$chainKey]) || (CoursePriceBook::offerFirst($chains[$chainKey]['price'], $price, $article['product']) ?? $price['date'] > $chains[$chainKey]['date'])) {
                        $chains[$chainKey] = ['price' => $price, 'date' => $price['date'], 'n' => $catalog['chains'][$chainKey]['name'], 'p' => CourseUnits::unitPrice($price['unitPrice'], $price['unit']), 'd' => $price['date']->format('d/m/Y'), 's' => $price['storeName']];
                    }
                }
                uasort($chains, static fn (array $a, array $b): int => $b['date'] <=> $a['date']);
                $labels = [];
                foreach ($article['labels'] as $chainKey => $seen) {
                    foreach ($seen as $label) {
                        $label = trim((string) $label);
                        if ($label !== '') {
                            $labels[CourseChains::fold($label)] ??= ['c' => $catalog['chains'][$chainKey]['name'] ?? '', 'l' => $label];
                        }
                    }
                }
                $german = $this->productManager->germanName($article['product']);
                $articles[] = array_filter([
                    'id' => $article['id'],
                    'type' => $entry['named'] ? $entry['name'] : null,
                    'typeId' => $entry['named'] ? $entry['group']->getPublicId() : null,
                    'name' => $article['label'],
                    'ticket' => $article['name'],
                    'brand' => $article['brand'],
                    'pack' => $article['contentText'],
                    'image' => $article['image'],
                    'family' => $entry['familyName'],
                    'german' => $german !== null && trim($german) !== '' ? trim($german) : null,
                    'labels' => array_values($labels),
                    'chains' => array_values(array_map(static fn (array $chain): array => ['n' => $chain['n'], 'p' => $chain['p'], 'd' => $chain['d'], 's' => $chain['s']], $chains)),
                    'bought' => $article['purchases'],
                    'recent' => $article['recent'],
                    'usual' => $article['usual'],
                ], static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
            }
        }

        return $this->built[$userId] = ['articles' => $articles, 'types' => $types];
    }

    /**
     * Un article tel que le choix le montre, avec sa precision a part; null s'il n'est plus en service.
     *
     * @return array<string, mixed>|null
     */
    public function profile(User $user, CourseProduct $product): ?array
    {
        foreach ($this->data($user)['articles'] as $article) {
            if ($article['id'] === $product->getPublicId()) {
                return $article + ['precision' => $this->articles->precision($product)];
            }
        }

        return null;
    }
}
