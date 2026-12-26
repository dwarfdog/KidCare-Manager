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
 * Les gestes sur une liste de courses: ajouter une ligne, la changer, la retirer.
 *
 * Les routes de l'ecran en ligne et la synchronisation des gestes faits sans reseau passent toutes par ici, pour
 * appliquer les memes regles. Chaque geste applique est note (CourseShopGesture): c'est ce qui permet de ne jamais
 * rejouer un geste deux fois et de savoir lequel de deux appareils a agi en dernier.
 * Rien n'est enregistre ici: a l'appelant de faire le flush.
 */
final class CourseShopListEditor
{
    public const OP_ADD = 'add';
    public const OP_CHECK = 'check';
    public const OP_UNCHECK = 'uncheck';
    public const OP_QUANTITY = 'qty';
    /** Boutons « + » et « − »: une difference, qui s'ajoute a la quantite du moment. */
    public const OP_STEP = 'step';
    public const OP_UNIT = 'unit';
    public const OP_ARTICLE = 'article';
    public const OP_REMOVE = 'remove';
    /**
     * Type choisi a l'ecran pour une ligne dont le type a ete reparti entre plusieurs
     * (CourseTypeSuccession::choices()).
     */
    public const OP_TYPE = 'type';
    private const ARTICLE_GONE = 'L\'article choisi n\'est plus dans ce type de produit : « %s » n\'a pas été changé.';
    private const TYPE_GONE = 'Le type de produit choisi n\'est plus proposé pour cette ligne : « %s » n\'a pas été changé.';
    /** Quantite la plus grande d'une ligne, saisie ou obtenue par des ajouts successifs. */
    public const MAX_QUANTITY = 9999.0;
    public const OPS = [self::OP_ADD, self::OP_CHECK, self::OP_UNCHECK, self::OP_QUANTITY, self::OP_STEP, self::OP_UNIT, self::OP_ARTICLE, self::OP_REMOVE, self::OP_TYPE];
    /** Identifiant du geste note pour la ligne du reste d'une coche: suivi de la ligne cochee (rest()). */
    public const PART = 'part-';
    /** De meme pour la ligne qui recoit ce qu'un « + » ajoute a une ligne cochee entre-temps (step()). */
    private const PLUS = 'plus-';
    /** Identifiants des quantites prises (« less- ») et rendues (« back- ») a une ligne cochee entre-temps (step(), parts()). */
    private const LESS = 'less-';
    private const BACK = 'back-';
    /** Pas des boutons « + » et « − » par unite (assets/alpine/shop/gestures.js, step()): un « − » ne descend pas dessous. */
    private const STEPS = [CourseProduct::UNIT_KG => 0.25, CourseProduct::UNIT_L => 0.25, CourseProduct::UNIT_G => 50.0, CourseProduct::UNIT_ML => 50.0];

    public function __construct(
        private readonly CourseProductGroupRepository $groups,
        private readonly CourseProductRepository $products,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseTypeSuccession $succession,
    ) {
    }

    /**
     * Ajoute un type de produit (cle « g... »), un article (cle « p... ») ou un texte libre.
     *
     * Le meme produit deja dans la liste et pas encore pris voit sa quantite augmenter: c'est alors sa ligne qui est
     * rendue.
     *
     * L'appareil peut nommer un type ou un article reuni a un autre depuis sa derniere lecture du catalogue: la ligne
     * va alors a celui qui l'a repris (CourseTypeSuccession). Un article archive sans suite est ignore: la ligne garde
     * le type, et « note » le dit.
     *
     * @param array<string, mixed> $data key, label, article, quantity, unit
     * @return array{item: ?CourseShoppingListItem, error: ?string, note: ?array{reason: string, message: string}} note: ce qui differe de l'ajout demande
     */
    public function add(User $user, CourseShoppingList $list, array $data): array
    {
        $key = is_string($data['key'] ?? null) ? $data['key'] : '';
        $label = trim(is_scalar($data['label'] ?? null) ? (string) $data['label'] : '');
        $group = str_starts_with($key, 'g') ? $this->groups->findOneForUserByPublicId($user, substr($key, 1)) : null;
        $product = str_starts_with($key, 'p') ? $this->products->findOneForUserByPublicId($user, substr($key, 1)) : null;
        if ($group !== null) {
            ['type' => $group, 'product' => $product] = $this->succession->current($user, $group);
        } elseif ($product !== null && $product->isArchived()) {
            $product = $this->succession->heir($user, $product) ?? $product;
        }
        $article = $this->article($user, $data['article'] ?? null);
        if ($article !== null && $group !== null && $article->getGroup() !== $group) {
            $article = null;
        }
        if ($group === null && $product === null && $label === '') {
            $name = $this->gestureName($user, $data);
            if ($key !== '' && $name !== '') {
                return ['item' => null, 'note' => null, 'error' => sprintf('« %s » n\'est plus au catalogue : il n\'a pas été ajouté à votre liste.', $name)];
            }

            return ['item' => null, 'note' => null, 'error' => 'Choisissez un type de produit ou un article du catalogue, ou écrivez le nom de ce qu\'il faut acheter.'];
        }
        $quantity = self::quantity($data['quantity'] ?? 1);
        $unit = in_array($data['unit'] ?? null, CourseProduct::UNITS, true) ? (string) $data['unit'] : CourseProduct::UNIT_PIECE;

        foreach ($list->getItems() as $existing) {
            if (!$existing->isChecked() && $existing->getUnit() === $unit && ($group !== null || $product !== null)
                && $existing->getGroup() === $group && $existing->getProduct() === ($group !== null ? $article : $product)) {
                $sum = round($existing->getDesiredQuantity() + $quantity, 3);
                $existing->setDesiredQuantity(min($sum, self::MAX_QUANTITY));

                return ['item' => $existing, 'error' => null, 'note' => $this->articleNote($user, $existing, $data) ?? ($sum > self::MAX_QUANTITY
                    ? ['reason' => 'quantity', 'message' => sprintf('La quantité d\'une ligne ne dépasse pas 9 999 : « %s » reste à 9 999.', $this->name($existing))]
                    : null)];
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

        return ['item' => $item, 'error' => null, 'note' => $this->articleNote($user, $item, $data)];
    }

    /**
     * Ce qu'il faut dire d'un ajout dont l'article demande n'est pas celui de la ligne: article archive sans suite, ou
     * range dans un autre type.
     *
     * @param array<string, mixed> $data le geste recu
     *
     * @return array{reason: string, message: string}|null
     */
    public function articleNote(User $user, CourseShoppingListItem $item, array $data): ?array
    {
        $wanted = is_scalar($data['article'] ?? null) ? trim((string) $data['article']) : '';
        if ($wanted === '') {
            return null;
        }
        $article = $this->article($user, $wanted);
        $kept = $item->getGroup() !== null
            ? $article !== null && $article->getGroup() === $item->getGroup()
            : $item->getProduct() === $article || $item->getProduct()?->getPublicId() === $wanted;

        return $kept ? null : ['reason' => 'article', 'message' => sprintf('L\'article choisi n\'est plus au catalogue, ou il a changé de type de produit : « %s » a été ajouté à votre liste sans cet article.', $this->name($item))];
    }

    /**
     * La part d'une ligne qu'une coche prend quand la ligne en demande plus: ce que montrait l'ecran a ce moment.
     *
     * @param mixed $shown { quantity, unit } joint a la coche par l'appareil
     *
     * @return float|null dans l'unite de la ligne; null: inconnue, d'une autre sorte d'unite, ou toute la ligne
     */
    public static function taken(CourseShoppingListItem $item, mixed $shown): ?float
    {
        if (!is_array($shown) || !is_numeric($shown['quantity'] ?? null) || !in_array($shown['unit'] ?? null, CourseProduct::UNITS, true)) {
            return null;
        }
        $taken = CourseUnits::convert((float) $shown['quantity'], $shown['unit'], $item->getUnit());
        $taken = $taken !== null ? round($taken, 3) : null;

        return $taken !== null && $taken > 0 && $taken < $item->getDesiredQuantity() ? $taken : null;
    }

    /**
     * Separe une ligne: elle garde $taken, et le reste va sur une ligne a prendre du meme produit (celle deja dans la
     * liste, ou une nouvelle), comme un ajout fait apres la coche.
     *
     * @return CourseShoppingListItem la ligne du reste
     */
    public function split(CourseShoppingList $list, CourseShoppingListItem $item, float $taken): CourseShoppingListItem
    {
        $rest = round($item->getDesiredQuantity() - $taken, 3);
        $item->setDesiredQuantity($taken);
        foreach ($list->getItems() as $twin) {
            if ($twin !== $item && !$twin->isChecked() && $twin->getUnit() === $item->getUnit() && ($item->getGroup() !== null || $item->getProduct() !== null)
                && $twin->getGroup() === $item->getGroup() && $twin->getProduct() === $item->getProduct() && $twin->getEncryptedBrand() === $item->getEncryptedBrand()) {
                return $twin->setDesiredQuantity(min(round($twin->getDesiredQuantity() + $rest, 3), self::MAX_QUANTITY));
            }
        }
        $again = (new CourseShoppingListItem())->setGroup($item->getGroup())->setProduct($item->getProduct())->setEncryptedLabel($item->getEncryptedLabel())
            ->setEncryptedBrand($item->getEncryptedBrand())->setDesiredQuantity($rest)->setUnit($item->getUnit());
        $list->addItem($again);

        return $again;
    }

    /**
     * Une coche vaut pour la quantite que l'ecran montrait: la ligne en demande plus, le reste va sur une ligne a
     * prendre. La ligne en demande autant ou moins: rien n'est separe, elle sera prise avec sa quantite.
     *
     * @param mixed $shown { quantity, unit }
     * @param int   $since heure du dernier changement de quantite: celle de la ligne du reste
     *
     * @return array{rest: CourseShoppingListItem, gesture: CourseShopGesture, note: array{reason: string, message: string}}|null gesture: celui note pour la ligne du reste
     */
    public function keepShown(User $user, CourseShoppingList $list, CourseShoppingListItem $item, mixed $shown, int $since): ?array
    {
        $taken = $item->isChecked() ? null : self::taken($item, $shown);
        if ($taken === null) {
            return null;
        }
        $rest = $this->split($list, $item, $taken);
        $gesture = $this->log($user, $list, $rest->getPublicId(), self::OP_ADD, $since, self::PART . $item->getPublicId() . '-' . bin2hex(random_bytes(4)));

        return ['rest' => $rest, 'gesture' => $gesture, 'note' => ['reason' => 'split', 'message' => sprintf(
            'La liste demandait plus de « %s » que votre écran : %s coché%s, comme sur votre écran, et une ligne de %s à prendre.',
            $this->name($item),
            CourseUnits::quantity($taken, $item->getUnit()),
            $taken >= 2 ? 's' : '',
            CourseUnits::quantity($rest->getDesiredQuantity(), $rest->getUnit())
        )]];
    }

    /**
     * Ajoute une difference a la quantite d'une ligne, entre le pas du bouton et la quantite la plus grande.
     *
     * La ligne a ete cochee alors que l'ecran la montrait a prendre: ce qui est ajoute va sur une ligne a prendre, celle du
     * reste. Un « − » est pris d'abord sur la ligne du reste; ce qu'il a pris sur la ligne cochee lui est rendu par le
     * « + » suivant.
     *
     * « logs »: les gestes a noter avec celui-ci ([ligne, op, identifiant ou null]), relus par parts().
     *
     * @param bool  $button    faux: la part d'un ajout change ou s'en va; ce qui reste peut etre plus petit que le pas du bouton
     * @param CourseShoppingListItem|null $rest      la ligne du reste (parts())
     * @param float $withdrawn ce que des « − » ont deja pris sur la ligne cochee (parts())
     *
     * @return array{rest: ?CourseShoppingListItem, gone: ?CourseShoppingListItem, logs: list<array{0: string, 1: string, 2: ?string}>, note: ?array{reason: string, message: string}} rest: la ligne du reste, si elle a change; gone: elle a quitte la liste
     */
    public function step(CourseShoppingList $list, CourseShoppingListItem $item, float $delta, bool $shownChecked, bool $button = true, ?CourseShoppingListItem $rest = null, float $withdrawn = 0.0): array
    {
        $ticked = $item->isChecked() && !$shownChecked;
        $rest = $ticked && $rest !== null && $rest !== $item && !$rest->isChecked() && $rest->getUnit() === $item->getUnit() ? $rest : null;
        $logs = [];
        $gone = null;
        if ($ticked && $delta < 0 && $rest !== null) {
            $left = round($rest->getDesiredQuantity() + $delta, 3);
            if ($left > 0) {
                $rest->setDesiredQuantity($left);

                return ['rest' => $rest, 'gone' => null, 'logs' => [], 'note' => null];
            }
            $list->removeItem($rest);
            $this->entityManager->remove($rest);
            $gone = $rest;
            $delta = $left;
        } elseif ($ticked && $delta > 0 && $withdrawn > 0) {
            $back = min($delta, $withdrawn);
            $item->setDesiredQuantity(round($item->getDesiredQuantity() + $back, 3));
            $logs[] = [$item->getPublicId(), self::OP_STEP, self::BACK . self::amount($back)];
            $delta = round($delta - $back, 3);
        }
        if (round($delta, 3) === 0.0) {
            return ['rest' => null, 'gone' => $gone, 'logs' => $logs, 'note' => null];
        }
        $before = $item->getDesiredQuantity();
        $sum = round($before + $delta, 3);
        if ($ticked && $delta > 0) {
            $item->setDesiredQuantity($sum);
            $rest = $this->split($list, $item, $before);
            $logs[] = [$rest->getPublicId(), self::OP_ADD, self::PLUS . $item->getPublicId() . '-' . bin2hex(random_bytes(4))];

            return ['rest' => $rest, 'gone' => null, 'logs' => $logs, 'note' => $this->addedNote($item, $rest)];
        }
        $least = !$button && $sum > 0 ? 0.0 : min($before, self::STEPS[$item->getUnit()] ?? 1.0);
        $item->setDesiredQuantity(max($least, min($sum, self::MAX_QUANTITY)));
        $taken = round($before - $item->getDesiredQuantity(), 3);
        if ($ticked && $taken > 0) {
            $logs[] = [$item->getPublicId(), self::OP_STEP, self::LESS . self::amount($taken)];
        }

        return ['rest' => null, 'gone' => $gone, 'logs' => $logs, 'note' => match (true) {
            $sum > self::MAX_QUANTITY => ['reason' => 'quantity', 'message' => sprintf('La quantité d\'une ligne ne dépasse pas 9 999 : « %s » reste à 9 999.', $this->name($item))],
            $sum < $least => ['reason' => 'quantity', 'message' => sprintf('« %s » reste à %s : le bouton « − » ne descend pas plus bas. Retirez la ligne si vous n\'en voulez plus.', $this->name($item), CourseUnits::quantity($least, $item->getUnit()))],
            default => null,
        }];
    }

    /**
     * Ce qu'enleve « Retirer », ou « − » sur une ligne montree a sa quantite la plus petite: la quantite de l'ecran, et non
     * la ligne entiere (step()).
     *
     * @param array<string, mixed>       $shown        { quantity, unit } joint au geste par l'appareil
     * @param bool                       $shownChecked la ligne etait cochee a l'ecran
     * @param CourseShoppingListItem|null $rest        la ligne du reste d'une ligne cochee (parts())
     *
     * @return float|null la difference, negative; 0: la ligne n'a rien de plus, elle s'en va; null: une autre sorte d'unite
     */
    public static function less(CourseShoppingListItem $item, array $shown, bool $shownChecked, ?CourseShoppingListItem $rest): ?float
    {
        $quantity = $shown['quantity'] ?? null;
        $delta = is_numeric($quantity) ? self::delta($item, -abs((float) $quantity), $shown['unit'] ?? null) : null;
        if ($delta === null) {
            return null;
        }
        $split = $item->isChecked() && !$shownChecked && $rest !== null && !$rest->isChecked();

        return $split || -$delta < $item->getDesiredQuantity() ? $delta : 0.0;
    }

    /**
     * Le message d'un retrait qui n'a enleve que la quantite de l'ecran (less()).
     *
     * @param array<string, mixed>   $shown { quantity, unit }
     * @param CourseShoppingListItem $left  la ligne qui demeure
     *
     * @return array{reason: string, message: string}
     */
    public function lessNote(CourseShoppingListItem $left, array $shown): array
    {
        $quantity = (float) $shown['quantity'];
        $stays = $left->getDesiredQuantity();

        return ['reason' => 'split', 'message' => sprintf(
            'La liste demandait plus de « %s » que votre écran : %s retiré%s, comme sur votre écran, et il en reste %s.',
            $this->name($left),
            CourseUnits::quantity($quantity, in_array($shown['unit'] ?? null, CourseProduct::UNITS, true) ? $shown['unit'] : $left->getUnit()),
            $quantity >= 2 ? 's' : '',
            CourseUnits::quantity($stays, $left->getUnit()) . ($left->isChecked() ? ' déjà coché' . ($stays >= 2 ? 's' : '') : ' à prendre')
        )];
    }

    /**
     * Le message d'un ajout sur une ligne cochee entre-temps.
     *
     * @return array{reason: string, message: string}
     */
    public function addedNote(CourseShoppingListItem $item, CourseShoppingListItem $rest): array
    {
        return ['reason' => 'split', 'message' => sprintf('« %s » a été coché entre-temps : ce que vous avez ajouté est sur une ligne de %s à prendre.', $this->name($item), CourseUnits::quantity($rest->getDesiredQuantity(), $rest->getUnit()))];
    }

    /**
     * Ce que les gestes notes disent d'une ligne cochee: la ligne de son reste, et ce que des « − » ont pris sur elle
     * depuis sa derniere coche (ou sa derniere quantite exacte).
     *
     * @param iterable<CourseShopGesture> $gestures ceux de la liste, dans l'ordre ou ils sont arrives
     *
     * @return array{rest: ?string, withdrawn: float} rest: identifiant public de la ligne
     */
    public static function parts(iterable $gestures, string $itemId): array
    {
        $rest = null;
        $withdrawn = 0.0;
        foreach ($gestures as $gesture) {
            $id = $gesture->getGestureId();
            if (str_starts_with($id, self::PART . $itemId . '-') || str_starts_with($id, self::PLUS . $itemId . '-')) {
                $rest = $gesture->getItemPublicId();
            } elseif ($gesture->getItemPublicId() !== $itemId) {
                continue;
            } elseif (str_starts_with($id, self::LESS) || str_starts_with($id, self::BACK)) {
                $amount = (int) base_convert(explode('-', $id)[1] ?? '0', 36, 10) / 1000;
                $withdrawn += str_starts_with($id, self::LESS) ? $amount : -$amount;
            } elseif (in_array($gesture->getOp(), [self::OP_CHECK, self::OP_UNCHECK, self::OP_QUANTITY, self::OP_UNIT], true)) {
                $withdrawn = 0.0;
            }
        }

        return ['rest' => $rest, 'withdrawn' => max(0.0, round($withdrawn, 3))];
    }

    /** Une quantite (au millieme) dans un identifiant de geste, suivie de quoi le rendre unique. */
    private static function amount(float $quantity): string
    {
        return base_convert((string) (int) round($quantity * 1000), 10, 36) . '-' . bin2hex(random_bytes(8));
    }

    /**
     * La difference demandee, dans l'unite de la ligne; null: illisible, nulle, ou d'une autre sorte d'unite.
     *
     * @param mixed $unit l'unite que l'ecran montrait
     */
    public static function delta(CourseShoppingListItem $item, mixed $delta, mixed $unit): ?float
    {
        if (!is_numeric($delta) || abs((float) $delta) > self::MAX_QUANTITY) {
            return null;
        }
        $delta = CourseUnits::convert((float) $delta, in_array($unit, CourseProduct::UNITS, true) ? $unit : $item->getUnit(), $item->getUnit());

        return $delta !== null && round($delta, 3) !== 0.0 ? round($delta, 3) : null;
    }

    /** Retire d'une ligne une part de sa quantite et la met sur une ligne a elle, du meme produit. */
    public function detach(CourseShoppingList $list, CourseShoppingListItem $item, float $share): CourseShoppingListItem
    {
        $item->setDesiredQuantity(round($item->getDesiredQuantity() - $share, 3));
        $part = (new CourseShoppingListItem())->setGroup($item->getGroup())->setProduct($item->getProduct())->setEncryptedLabel($item->getEncryptedLabel())
            ->setEncryptedBrand($item->getEncryptedBrand())->setDesiredQuantity($share)->setUnit($item->getUnit())->setChecked($item->isChecked());
        $list->addItem($part);

        return $part;
    }

    /**
     * Reunit a une ligne decochee celle du meme produit que l'ecran montrait aussi a prendre: la ligne decochee reste,
     * avec les deux quantites. Rien n'est reuni quand quelque chose les distingue (type, article, marque, texte libre,
     * unite, coche) ou quand la somme depasse la quantite la plus grande d'une ligne.
     *
     * @return bool vrai: $twin a quitte la liste
     */
    public function rejoin(CourseShoppingList $list, CourseShoppingListItem $item, CourseShoppingListItem $twin): bool
    {
        $sum = round($item->getDesiredQuantity() + $twin->getDesiredQuantity(), 3);
        $text = fn (?string $value): string => $value !== null ? (string) $this->encryption->decrypt($value) : '';
        if ($twin === $item || $item->isChecked() || $twin->isChecked() || $item->getUnit() !== $twin->getUnit() || $sum > self::MAX_QUANTITY
            || $item->getGroup() !== $twin->getGroup() || $item->getProduct() !== $twin->getProduct()
            || $text($item->getEncryptedBrand()) !== $text($twin->getEncryptedBrand()) || $text($item->getEncryptedLabel()) !== $text($twin->getEncryptedLabel())) {
            return false;
        }
        $item->setDesiredQuantity($sum);
        $list->removeItem($twin);
        $this->entityManager->remove($twin);

        return true;
    }

    /** Message d'un geste qui n'a rien pu changer a sa ligne. $name: le nom de cette ligne. */
    public static function unchanged(string $op, string $name): string
    {
        return sprintf(match ($op) {
            self::OP_ARTICLE => self::ARTICLE_GONE,
            self::OP_TYPE => self::TYPE_GONE,
            default => 'Ce geste n\'a pas été compris : « %s » n\'a pas été changé.',
        }, $name);
    }

    /** L'article demande, ou celui qui l'a repris; null: aucun, inconnu, ou archive sans suite. */
    private function article(User $user, mixed $publicId): ?CourseProduct
    {
        $publicId = is_scalar($publicId) ? trim((string) $publicId) : '';
        $article = $publicId !== '' ? $this->products->findOneForUserByPublicId($user, $publicId) : null;

        return $article !== null ? $this->succession->heir($user, $article) : null;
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
     * Le nom de la ligne, tel que la liste le montre: son type de produit, sinon son article, sinon son texte libre.
     */
    public function name(CourseShoppingListItem $item): string
    {
        return $this->encryption->decrypt($item->getGroup()?->getEncryptedName() ?? $item->getProduct()?->getEncryptedName() ?? $item->getEncryptedLabel()) ?? '';
    }

    /**
     * Le nom de ce qu'un geste vise: celui de sa ligne si elle est dans la liste, sinon celui que l'appareil a joint
     * (« name », ou « label »), sinon celui du type ou de l'article demande. Vide: inconnu.
     *
     * @param array<string, mixed> $data le geste recu
     */
    public function gestureName(User $user, array $data, ?CourseShoppingListItem $item = null): string
    {
        if ($item !== null) {
            return $this->name($item);
        }
        foreach (['name', 'label'] as $field) {
            $name = is_scalar($data[$field] ?? null) ? trim((string) $data[$field]) : '';
            if ($name !== '') {
                return mb_substr($name, 0, 120);
            }
        }
        $key = is_string($data['key'] ?? null) ? $data['key'] : '';
        $wanted = match ($key[0] ?? '') {
            'g' => $this->groups->findOneForUserByPublicId($user, substr($key, 1)),
            'p' => $this->products->findOneForUserByPublicId($user, substr($key, 1)),
            default => null,
        };

        return $wanted !== null ? (string) $this->encryption->decrypt($wanted->getEncryptedName()) : '';
    }

    /**
     * Applique a une ligne les champs presents: remove, quantity, unit, checked, article, type.
     *
     * Apres « type », l'appelant enregistre puis appelle CourseListLineMerger::merge(): la liste portait peut-etre deja
     * ce produit.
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
            $article = $this->article($user, $data['article']);
            // Un article demande qui n'est plus dans ce type (archive, range ailleurs) ne change rien a la ligne: elle
            // garde ses prix, et l'appelant dit pourquoi (unchanged()).
            if (in_array($data['article'], [null, ''], true) || ($article !== null && $article->getGroup() === $item->getGroup())) {
                $item->setProduct($article);
                $ops[] = self::OP_ARTICLE;
            }
        }
        $current = $item->getGroup() !== null ? 'g' . $item->getGroup()->getPublicId() : 'p' . $item->getProduct()?->getPublicId();
        if (is_string($data['type'] ?? null) && $data['type'] === $current) {
            // La ligne designe deja ce type (ou cet article): choisi aussi ailleurs entre-temps.
            $ops[] = self::OP_TYPE;
        } elseif (is_string($data['type'] ?? null) && $item->getGroup() !== null) {
            // Seulement un des types proposes pour cette ligne.
            $chosen = in_array($data['type'], array_column($this->succession->choices($user, $item->getGroup()), 'key'), true) ? $data['type'] : '';
            if (str_starts_with($chosen, 'g')) {
                $group = $this->groups->findOneForUserByPublicId($user, substr($chosen, 1));
                $item->setProduct($item->getProduct()?->getGroup() === $group ? $item->getProduct() : null)->setGroup($group);
                $ops[] = self::OP_TYPE;
            } elseif (str_starts_with($chosen, 'p')) {
                $item->setProduct($this->products->findOneForUserByPublicId($user, substr($chosen, 1)))->setGroup(null);
                $ops[] = self::OP_TYPE;
            }
        }

        return $ops;
    }

    /** Note un geste applique. Sans identifiant (« Tout décocher »), il en recoit un; sans heure, celle du serveur. */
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

        return $quantity > 0 ? min(round($quantity, 3), self::MAX_QUANTITY) : 1.0;
    }
}
