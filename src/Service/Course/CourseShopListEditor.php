<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseShopGesture;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Entity\User;
use App\Repository\CourseProductGroupRepository;
use App\Repository\CourseProductRepository;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Les gestes sur une liste de courses: ajouter une ligne, la changer, la retirer. Les routes de l'ecran en
 * ligne et la synchronisation des gestes faits sans reseau passent toutes par ici, pour appliquer les
 * memes regles. Chaque geste applique est note (CourseShopGesture): c'est ce qui permet de ne jamais
 * rejouer un geste deux fois et de savoir lequel de deux appareils a parle en dernier.
 * Rien n'est enregistre ici: a l'appelant de faire le flush.
 */
final class CourseShopListEditor
{
    public const OP_ADD = 'add';
    public const OP_CHECK = 'check';
    public const OP_UNCHECK = 'uncheck';
    public const OP_QUANTITY = 'qty';
    public const OP_UNIT = 'unit';
    public const OP_ARTICLE = 'article';
    public const OP_REMOVE = 'remove';
    public const OPS = [self::OP_ADD, self::OP_CHECK, self::OP_UNCHECK, self::OP_QUANTITY, self::OP_UNIT, self::OP_ARTICLE, self::OP_REMOVE];

    public function __construct(
        private readonly CourseProductGroupRepository $groups,
        private readonly CourseProductRepository $products,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Ajoute un nom usuel (cle « g... »), un article (cle « p... ») ou un texte libre. Le meme produit deja
     * dans la liste et pas encore pris voit sa quantite augmenter: c'est alors sa ligne qui est rendue.
     *
     * @param array<string, mixed> $data key, label, article, quantity, unit
     * @return array{item: ?CourseShoppingListItem, error: ?string}
     */
    public function add(User $user, CourseShoppingList $list, array $data): array
    {
        $key = is_string($data['key'] ?? null) ? $data['key'] : '';
        $label = trim(is_scalar($data['label'] ?? null) ? (string) $data['label'] : '');
        $group = str_starts_with($key, 'g') ? $this->groups->findOneForUserByPublicId($user, substr($key, 1)) : null;
        $product = str_starts_with($key, 'p') ? $this->products->findOneForUserByPublicId($user, substr($key, 1)) : null;
        $articleId = trim(is_scalar($data['article'] ?? null) ? (string) $data['article'] : '');
        $article = $articleId !== '' ? $this->products->findOneForUserByPublicId($user, $articleId) : null;
        if ($article !== null && $group !== null && $article->getGroup() !== $group) {
            $article = null;
        }
        if ($group === null && $product === null && $label === '') {
            return ['item' => null, 'error' => 'Choisissez un produit, ou écrivez le nom d\'un article.'];
        }
        $quantity = self::quantity($data['quantity'] ?? 1);
        $unit = in_array($data['unit'] ?? null, CourseProduct::UNITS, true) ? (string) $data['unit'] : CourseProduct::UNIT_PIECE;

        foreach ($list->getItems() as $existing) {
            if (!$existing->isChecked() && $existing->getUnit() === $unit && ($group !== null || $product !== null)
                && $existing->getGroup() === $group && $existing->getProduct() === ($group !== null ? $article : $product)) {
                $existing->setDesiredQuantity($existing->getDesiredQuantity() + $quantity);

                return ['item' => $existing, 'error' => null];
            }
        }
        $item = (new CourseShoppingListItem())
            ->setGroup($group)
            ->setProduct($group !== null ? $article : $product)
            // Un article libre n'est pas au catalogue: il porte son nom, et n'aura pas de prix.
            ->setEncryptedLabel($group === null && $product === null ? $this->encryption->encrypt(mb_substr($label, 0, 120)) : null)
            ->setDesiredQuantity($quantity)
            ->setUnit($unit);
        $list->addItem($item);

        return ['item' => $item, 'error' => null];
    }

    public function find(CourseShoppingList $list, string $itemId): ?CourseShoppingListItem
    {
        foreach ($list->getItems() as $item) {
            if ($item->getPublicId() === $itemId) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Applique a une ligne les champs presents: remove, quantity, unit, checked, article.
     *
     * @param array<string, mixed> $data
     * @return list<string> les gestes faits (constantes OP_*)
     */
    public function change(User $user, CourseShoppingList $list, CourseShoppingListItem $item, array $data): array
    {
        if (($data['remove'] ?? false) === true) {
            $list->removeItem($item);
            $this->entityManager->remove($item);

            return [self::OP_REMOVE];
        }
        $ops = [];
        if (array_key_exists('quantity', $data)) {
            $item->setDesiredQuantity(self::quantity($data['quantity']));
            $ops[] = self::OP_QUANTITY;
        }
        if (in_array($data['unit'] ?? null, CourseProduct::UNITS, true)) {
            $item->setUnit((string) $data['unit']);
            $ops[] = self::OP_UNIT;
        }
        if (array_key_exists('checked', $data)) {
            $item->setChecked((bool) $data['checked']);
            $ops[] = $item->isChecked() ? self::OP_CHECK : self::OP_UNCHECK;
        }
        if (array_key_exists('article', $data) && $item->getGroup() !== null) {
            $articleId = trim(is_scalar($data['article']) ? (string) $data['article'] : '');
            $article = $articleId !== '' ? $this->products->findOneForUserByPublicId($user, $articleId) : null;
            $item->setProduct($article !== null && $article->getGroup() === $item->getGroup() ? $article : null);
            $ops[] = self::OP_ARTICLE;
        }

        return $ops;
    }

    /**
     * Note un geste applique. Sans identifiant (geste fait en ligne), il en recoit un; sans heure, celle du serveur.
     */
    public function log(User $user, CourseShoppingList $list, ?string $itemPublicId, string $op, ?int $madeAtMs = null, ?string $gestureId = null): CourseShopGesture
    {
        $gesture = (new CourseShopGesture())
            ->setUser($user)
            ->setShoppingList($list)
            ->setItemPublicId($itemPublicId)
            ->setOp($op)
            ->setMadeAtMs($madeAtMs ?? self::nowMs())
            ->setGestureId($gestureId ?? 'srv-' . bin2hex(random_bytes(16)));
        $this->entityManager->persist($gesture);

        return $gesture;
    }

    public static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    public static function quantity(mixed $value): float
    {
        $quantity = (float) str_replace(',', '.', (string) (is_scalar($value) ? $value : 1));

        return $quantity > 0 ? min(round($quantity, 3), 9999.0) : 1.0;
    }
}
