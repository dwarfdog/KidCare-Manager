<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseProductMergeSuggestion;
use App\Entity\User;
use App\Repository\CourseProductGroupRepository;
use App\Repository\CourseProductMergeSuggestionRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Range le catalogue sur deux niveaux:
 *  - le nom usuel (App\Entity\CourseProductGroup) regroupe les produits equivalents, toutes marques
 *    confondues: deux produits qui portent le meme nom usuel sont dans le meme groupe;
 *  - deux fiches du meme article sont reunies en une seule quand c'est sûr (meme code-barres, ou meme
 *    nom usuel, meme marque et meme contenance), et proposees a l'utilisateur sinon.
 */
final class CourseProductOrganizer
{
    /** @var array<int, array<string, CourseProductGroup>> groupes par utilisateur et par nom normalise */
    private array $groups = [];

    public function __construct(
        private readonly CourseProductRepository $products,
        private readonly CourseProductGroupRepository $groupRepository,
        private readonly CourseProductMergeSuggestionRepository $suggestions,
        private readonly CourseReceiptLineRepository $lines,
        private readonly CourseProductManager $productManager,
        private readonly BankEncryptionService $encryption,
        private readonly CourseAuditLogger $auditLogger,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** Nom usuel d'un produit, ou null s'il n'en a pas. */
    public function usualName(CourseProduct $product): ?string
    {
        return $product->getGroup() !== null ? $this->encryption->decrypt($product->getGroup()->getEncryptedName()) : null;
    }

    public function groupName(CourseProductGroup $group): string
    {
        return $this->encryption->decrypt($group->getEncryptedName());
    }

    public function brand(CourseProduct $product): ?string
    {
        return $product->getEncryptedBrand() !== null ? $this->encryption->decrypt($product->getEncryptedBrand()) : null;
    }

    /** @return list<string> noms usuels deja en usage, par ordre alphabetique */
    public function usualNames(User $user): array
    {
        $names = array_map(fn (CourseProductGroup $group): string => $this->groupName($group), array_values($this->groupsOf($user)));
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    /**
     * Donne son nom usuel a un produit: il rejoint le groupe de ce nom, cree au besoin. Un nom vide le
     * sort de tout groupe.
     */
    public function assign(User $user, CourseProduct $product, string $usualName): ?CourseProductGroup
    {
        $usualName = self::cleanName($usualName);
        $previous = $product->getGroup();
        if ($usualName === '') {
            $product->setGroup(null);
            // L'article garde l'unite de comparaison du nom usuel quitte (choix de l'utilisateur).
            if ($previous !== null && $product->getCompareUnit() === null) {
                $product->setCompareUnit($previous->getCompareUnit());
            }
            $this->productManager->handOver($previous, $product, $product);

            return null;
        }
        $key = self::key($usualName);
        $groups = $this->groupsOf($user);
        if (!isset($groups[$key])) {
            $group = (new CourseProductGroup())->setUser($user)->setEncryptedName($this->encryption->encrypt($usualName) ?? '');
            $this->entityManager->persist($group);
            $this->groups[(int) $user->getId()][$key] = $group;
            $groups[$key] = $group;
        }
        $product->setGroup($groups[$key]);
        // Le nom usuel quitte ne regroupe peut-etre plus rien: ses lignes de liste et ses prix du jour suivent.
        $this->productManager->handOver($previous, $product, $product);

        return $groups[$key];
    }

    /** Corrige l'ecriture d'un nom usuel (majuscule, accent) sans changer ce qu'il regroupe. */
    public function rename(CourseProductGroup $group, string $usualName): void
    {
        $usualName = self::cleanName($usualName);
        if ($usualName === '' || $usualName === $this->groupName($group)) {
            return;
        }
        $group->setEncryptedName($this->encryption->encrypt($usualName) ?? '');
        unset($this->groups[(int) $group->getUser()?->getId()]);
    }

    /**
     * Reunit les fiches du meme article quand c'est sûr, propose les autres rapprochements, et archive
     * les noms usuels qui ne regroupent plus rien.
     *
     * @param list<array{0: CourseProduct, 1: CourseProduct, 2: string}> $hints paires signalees par la recherche (meme article sous deux libelles), avec la raison
     * @return array{merged: int, proposed: int}
     */
    public function organize(User $user, array $hints = []): array
    {
        $this->entityManager->flush();
        $purchases = $this->lines->countConfirmedByProduct($user);
        $active = $this->products->findActiveForUser($user);
        $merged = 0;
        $proposed = 0;

        // 1. Fiches sûrement identiques: meme code-barres LU SUR UN TICKET des deux cotes, ou meme nom usuel
        // + meme marque + meme contenance. Un code-barres que la fiche tient d'ailleurs (la recherche de
        // Claude, surtout) ne suffit pas a reunir d'office: ce rapprochement-la est seulement propose.
        $read = $this->lines->barcodesReadByProduct($user);
        $buckets = [];
        $byCode = [];
        foreach ($active as $product) {
            if ($product->getBarcode() !== null && $product->getBarcode() !== '') {
                // Deux ecritures du meme code (avec ou sans zeros devant) designent le meme article.
                $code = ltrim($product->getBarcode(), '0');
                $byCode['c' . $code][] = $product;
                foreach (array_keys($read[(int) $product->getId()] ?? []) as $seen) {
                    if (CourseBarcodeLookup::same((string) $seen, $product->getBarcode())) {
                        $buckets['code:' . $code][] = $product;
                        break;
                    }
                }
            }
            $brand = self::key((string) $this->brand($product));
            if ($product->getGroup() !== null && $brand !== '' && $product->getPackageQuantity() !== null && $product->getContentUnit() !== null && $product->getResearchConfidence() === 'high') {
                $buckets[sprintf('same:%d:%s:%s:%s', $product->getGroup()->getId() ?? spl_object_id($product->getGroup()), $brand, rtrim(rtrim(number_format($product->getPackageQuantity(), 3, '.', ''), '0'), '.'), $product->getContentUnit())][] = $product;
            }
        }
        $gone = [];
        foreach ($buckets as $bucket) {
            $bucket = array_values(array_filter($bucket, static fn (CourseProduct $product): bool => !isset($gone[spl_object_id($product)])));
            if (count($bucket) < 2) {
                continue;
            }
            // La fiche la plus achetee est gardee; a egalite, la plus ancienne.
            usort($bucket, static fn (CourseProduct $a, CourseProduct $b): int => [$purchases[$b->getId()] ?? 0, $a->getId()] <=> [$purchases[$a->getId()] ?? 0, $b->getId()]);
            $target = array_shift($bucket);
            foreach ($bucket as $source) {
                $this->productManager->merge($user, $source, $target);
                $gone[spl_object_id($source)] = true;
                ++$merged;
            }
        }

        // 2. Rapprochements a proposer: ce que la recherche a signale, et les fiches du meme nom usuel et
        // de la meme marque dont la contenance manque d'un cote.
        $pairs = [];
        foreach ($hints as [$a, $b, $reason]) {
            $pairs[] = [$a, $b, $reason];
        }
        foreach ($byCode as $same) {
            for ($i = 0, $count = count($same); $i < $count; ++$i) {
                for ($j = $i + 1; $j < $count; ++$j) {
                    $pairs[] = [$same[$i], $same[$j], sprintf('Même code-barres (%s), qui n\'a pas été lu sur un ticket pour chacune des deux fiches : à vérifier avant de les réunir.', (string) $same[$i]->getBarcode())];
                }
            }
        }
        $byBrand = [];
        foreach ($active as $product) {
            $brand = self::key((string) $this->brand($product));
            if (!isset($gone[spl_object_id($product)]) && $product->getGroup() !== null && $brand !== '') {
                $byBrand[spl_object_id($product->getGroup()) . ':' . $brand][] = $product;
            }
        }
        foreach ($byBrand as $same) {
            for ($i = 0, $count = count($same); $i < $count; ++$i) {
                for ($j = $i + 1; $j < $count; ++$j) {
                    // Deux tailles connues et differentes de la meme marque sont deux articles, pas un double.
                    if (!self::sameOrUnknownContent($same[$i], $same[$j])) {
                        continue;
                    }
                    $pairs[] = [$same[$i], $same[$j], sprintf('Même nom usuel (« %s ») et même marque (%s).', (string) $this->usualName($same[$i]), (string) $this->brand($same[$i]))];
                }
            }
        }
        foreach ($pairs as [$a, $b, $reason]) {
            if ($a === $b || isset($gone[spl_object_id($a)]) || isset($gone[spl_object_id($b)]) || $a->isArchived() || $b->isArchived() || $this->suggestions->existsForPair($user, $a, $b)) {
                continue;
            }
            [$target, $source] = ($purchases[$a->getId()] ?? 0) >= ($purchases[$b->getId()] ?? 0) ? [$a, $b] : [$b, $a];
            $this->entityManager->persist((new CourseProductMergeSuggestion())->setUser($user)->setProduct($source)->setTarget($target)->setEncryptedReason($this->encryption->encrypt($reason) ?? ''));
            $this->entityManager->flush();
            ++$proposed;
        }

        // 3. Un nom usuel qui ne regroupe plus aucun produit n'a plus lieu d'etre.
        $used = [];
        foreach ($this->products->findActiveForUser($user) as $product) {
            if ($product->getGroup() !== null) {
                $used[$product->getGroup()->getId() ?? spl_object_id($product->getGroup())] = true;
            }
        }
        foreach ($this->groupRepository->findActiveForUser($user) as $group) {
            if (!isset($used[$group->getId()])) {
                $group->archive();
            }
        }
        unset($this->groups[(int) $user->getId()]);
        $this->entityManager->flush();
        if ($merged > 0 || $proposed > 0) {
            $this->auditLogger->record($user, 'courses.catalogue.organize', 'course_product', '', ['merged' => $merged, 'proposed' => $proposed]);
        }

        return ['merged' => $merged, 'proposed' => $proposed];
    }

    /**
     * Accepte une proposition: la fiche est reprise par l'autre. Quand la reunion n'est plus possible
     * (une des deux fiches a ete archivee ou reunie ailleurs entre-temps), la proposition est close sans
     * etre notee « acceptee », et l'appelant le sait.
     *
     * @return bool vrai si les deux fiches ont ete reunies
     */
    public function accept(User $user, CourseProductMergeSuggestion $suggestion): bool
    {
        $source = $suggestion->getProduct();
        $target = $suggestion->getTarget();
        if ($suggestion->isPending() && $source !== null && $target !== null && !$source->isArchived() && !$target->isArchived()) {
            $this->productManager->merge($user, $source, $target);
            $suggestion->decide(true);

            return true;
        }
        if ($suggestion->isPending()) {
            $suggestion->decide(false);
        }

        return false;
    }

    public function refuse(CourseProductMergeSuggestion $suggestion): void
    {
        $suggestion->decide(false);
    }

    public function reason(CourseProductMergeSuggestion $suggestion): string
    {
        return $this->encryption->decrypt($suggestion->getEncryptedReason());
    }

    /** @return array<string, CourseProductGroup> */
    private function groupsOf(User $user): array
    {
        $id = (int) $user->getId();
        if (!isset($this->groups[$id])) {
            $this->groups[$id] = [];
            foreach ($this->groupRepository->findActiveForUser($user) as $group) {
                $this->groups[$id][self::key($this->groupName($group))] ??= $group;
            }
        }

        return $this->groups[$id];
    }

    private static function sameOrUnknownContent(CourseProduct $a, CourseProduct $b): bool
    {
        if ($a->getPackageQuantity() === null || $b->getPackageQuantity() === null || $a->getContentUnit() === null || $b->getContentUnit() === null) {
            return true;
        }
        $converted = CourseUnits::convert((float) $b->getPackageQuantity(), $b->getContentUnit(), $a->getContentUnit());

        return $converted !== null && abs($converted - (float) $a->getPackageQuantity()) < 0.0005;
    }

    /** Nom usuel presentable: espaces reduits, premiere lettre en majuscule, 120 caracteres au plus. */
    public static function cleanName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        $name = mb_substr($name, 0, 120);

        return $name === '' ? '' : mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
    }

    /** Cle de comparaison de deux noms: sans majuscule, sans accent, espaces reduits. */
    public static function key(string $name): string
    {
        // Table ecrite a la main: iconv ne translittere pas de la meme facon d'une machine a l'autre.
        // Minuscules et espaces reduits d'abord: « × » doit encore etre la pour devenir « x » (la regle des
        // alias, CourseStoreAlias::normalize(), en ferait un espace).
        $name = strtr(mb_strtolower(trim(preg_replace('/\s+/', ' ', $name) ?? '')), [
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ç' => 'c', 'î' => 'i', 'ï' => 'i',
            'ô' => 'o', 'ö' => 'o', 'û' => 'u', 'ù' => 'u', 'ü' => 'u', 'ß' => 'ss', 'œ' => 'oe', 'æ' => 'ae', '×' => 'x',
        ]);

        return trim(preg_replace('/[^a-z0-9]+/', ' ', $name) ?? '');
    }
}
