<?php

namespace App\Service\Course;

use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseProductMergeSuggestion;
use App\Entity\CourseSubcategory;
use App\Entity\User;
use App\Repository\CourseProductGroupRepository;
use App\Repository\CourseProductMergeSuggestionRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Range le catalogue sur deux niveaux:
 *  - le type de produit (App\Entity\CourseProductGroup) regroupe les articles equivalents, toutes marques confondues:
 *    deux articles qui portent le meme type sont dans le meme groupe. La famille et la sous-categorie se reglent sur le
 *    type et valent pour tous ses articles: un article qui rejoint un type prend les siennes;
 *  - deux fiches du meme article sont reunies en une seule quand c'est sur (meme code-barres, ou meme type, meme marque
 *    et meme contenance), et seulement proposees sinon.
 */
final class CourseProductOrganizer implements ResetInterface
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
        private readonly CourseDuplicateFinder $duplicates,
        private readonly CourseTypeSuccession $succession,
    ) {
    }

    /**
     * L'ouvrier de la file garde les services d'un travail a l'autre, mais pas les entites: rien de lu pendant un
     * travail ne sert au suivant.
     */
    public function reset(): void
    {
        $this->groups = [];
    }

    /** Type de produit d'un produit, ou null s'il n'en a pas. */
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

    /** @return list<string> types de produit deja en usage, par ordre alphabetique */
    public function usualNames(User $user): array
    {
        $names = array_map(fn (CourseProductGroup $group): string => $this->groupName($group), array_values($this->groupsOf($user)));

        return CourseOrder::sort($names, static fn (string $name): string => $name);
    }

    /**
     * Donne son type de produit a un produit: il rejoint le groupe de ce nom, cree au besoin.
     *
     * Un nom vide le sort de tout groupe.
     */
    public function assign(User $user, CourseProduct $product, string $usualName, bool $byMachine = false): ?CourseProductGroup
    {
        $usualName = self::cleanName($usualName);
        $previous = $product->getGroup();
        if ($usualName === '') {
            $product->setGroup(null);
            // Type retire a la main: la recherche automatique de Claude ne le redonne pas.
            if ($previous !== null) {
                $product->setGroupByUser(!$byMachine);
            }
            // L'article garde l'unite de comparaison du type de produit quitte, et l'origine de ce reglage (manuelle ou
            // automatique).
            if ($previous !== null && $product->getCompareUnit() === null) {
                $product->setCompareUnit($previous->getCompareUnit(), $previous->getCompareLabel(), $previous->isCompareByUser());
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
        // Un article qui rejoint un type en prend la famille et la sous-categorie. Type choisi a la main: les
        // rangements automatiques de Claude ne deplacent pas cet article.
        if ($previous !== $groups[$key]) {
            $product->setGroupByUser(!$byMachine);
            $this->alignWithType($product);
        }
        // Le type de produit quitte ne regroupe peut-etre plus rien: ses lignes de liste et ses prix du jour suivent.
        $this->productManager->handOver($previous, $product, $product);

        return $groups[$key];
    }

    public function precision(CourseProduct $product): ?string
    {
        $precision = $product->getEncryptedPrecision() !== null ? trim((string) $this->encryption->decrypt($product->getEncryptedPrecision())) : '';

        return $precision !== '' ? $precision : null;
    }

    /** Un type de produit en service, par son nom (a une majuscule ou un accent pres), ou null. */
    public function typeNamed(User $user, string $name): ?CourseProductGroup
    {
        return $this->groupsOf($user)[self::key(self::cleanName($name))] ?? null;
    }

    /** @return list<CourseProduct> articles en service d'un type de produit, tels qu'ils sont enregistres */
    public function members(CourseProductGroup $group): array
    {
        return $group->getId() === null ? [] : array_values($this->products->findBy(['group' => $group, 'archivedAt' => null], ['id' => 'ASC']));
    }

    /** Vrai quand la famille de cet article ne depend que de lui: il n'a pas de type, ou il en est le seul article. */
    public function ownsItsFamily(CourseProduct $product): bool
    {
        $group = $product->getGroup();

        return $group === null || $group->isArchived() || array_filter($this->members($group), static fn (CourseProduct $other): bool => $other !== $product) === [];
    }

    /**
     * Famille et sous-categorie d'un type de produit d'apres ses articles: celles du plus grand nombre; a egalite,
     * celles de l'article le plus achete (puis du plus ancien).
     *
     * Un article sans famille ne vote pas; la sous-categorie est choisie parmi celles de la famille retenue.
     *
     * @param list<CourseProduct> $members
     * @param array<int, int>     $purchases achats confirmes par identifiant de produit
     *
     * @return array{0: ?CourseCategory, 1: ?CourseSubcategory}
     */
    public static function majority(array $members, array $purchases = []): array
    {
        $pick = static function (array $votes): mixed {
            // Le plus de voix, puis l'article le plus achete, puis le plus ancien.
            uasort($votes, static fn (array $a, array $b): int => [$b['count'], $b['bought'], $a['first']] <=> [$a['count'], $a['bought'], $b['first']]);

            return $votes !== [] ? reset($votes)['value'] : null;
        };
        $vote = static function (array &$votes, object $value, CourseProduct $product) use ($purchases): void {
            $key = spl_object_id($value);
            $bought = $purchases[(int) $product->getId()] ?? 0;
            $votes[$key] ??= ['value' => $value, 'count' => 0, 'bought' => -1, 'first' => PHP_INT_MAX];
            ++$votes[$key]['count'];
            $votes[$key]['bought'] = max($votes[$key]['bought'], $bought);
            $votes[$key]['first'] = min($votes[$key]['first'], (int) ($product->getId() ?? PHP_INT_MAX));
        };
        $families = [];
        foreach ($members as $product) {
            if ($product->getCategory() !== null) {
                $vote($families, $product->getCategory(), $product);
            }
        }
        $category = $pick($families);
        $subs = [];
        foreach ($members as $product) {
            $sub = $product->getSubcategory();
            if ($category !== null && $sub !== null && !$sub->isArchived() && $sub->getCategory() === $category) {
                $vote($subs, $sub, $product);
            }
        }

        return [$category, $pick($subs)];
    }

    /**
     * Range des articles (tous ceux d'un type) dans cette famille et cette sous-categorie.
     *
     * Les tickets deja confirmes et la repartition de leurs operations dans la Banque ne sont pas reecrits: la nouvelle
     * famille vaut pour les prochains tickets.
     *
     * @param iterable<CourseProduct> $members
     * @param bool|null               $byUser vrai: famille saisie manuellement, exclue des traitements automatiques;
     *     null: marque inchangee
     *
     * @return int nombre d'articles dont la famille ou la sous-categorie a change
     */
    public function classify(iterable $members, ?CourseCategory $category, ?CourseSubcategory $sub, ?bool $byUser = null): int
    {
        $sub = $sub !== null && $category !== null && $sub->getCategory() === $category ? $sub : null;
        $changed = 0;
        foreach ($members as $product) {
            if ($product->getCategory() !== $category || $product->getSubcategory() !== $sub) {
                $product->setCategory($category)->setSubcategory($sub);
                ++$changed;
            }
            if ($byUser !== null && $category !== null) {
                $product->setCategoryByUser($byUser);
            }
        }

        return $changed;
    }

    /**
     * Donne a un article la famille et la sous-categorie de son type (celles de ses autres articles).
     *
     * Sans autre article, ou si aucun n'a de famille, l'article garde les siennes.
     *
     * @return bool vrai si l'article a change de famille ou de sous-categorie
     */
    public function alignWithType(CourseProduct $product): bool
    {
        $group = $product->getGroup();
        if ($group === null || $group->isArchived()) {
            return false;
        }
        $others = array_values(array_filter($this->members($group), static fn (CourseProduct $other): bool => $other !== $product));
        [$category, $sub] = self::majority($others);
        if ($category === null) {
            return false;
        }
        $byUser = array_filter($others, static fn (CourseProduct $other): bool => $other->isCategoryByUser()) !== [];

        return $this->classify([$product], $category, $sub, $byUser ?: null) > 0;
    }

    /**
     * Remet en service un article archive.
     *
     * Son type revient avec lui s'il avait ete archive faute d'article; si un autre type en service porte ce nom
     * depuis, l'article le rejoint (et en prend la famille).
     */
    public function restore(User $user, CourseProduct $product): void
    {
        if ($product->getUser() !== $user || !$product->isArchived()) {
            return;
        }
        $product->restore();
        $group = $product->getGroup();
        if ($group !== null && $group->isArchived()) {
            $namesake = $this->typeNamed($user, $this->groupName($group));
            if ($namesake !== null && $namesake !== $group) {
                $product->setGroup($namesake);
                $this->alignWithType($product);
            } else {
                $group->restore();
                unset($this->groups[(int) $user->getId()]);
            }
        } elseif ($group !== null) {
            $this->alignWithType($product);
        }
        $this->auditLogger->record($user, 'courses.product.restore', 'course_product', $product->getPublicId());
    }

    /** Corrige l'ecriture d'un type de produit (majuscule, accent) sans changer ce qu'il regroupe. */
    public function rename(CourseProductGroup $group, string $usualName, bool $byMachine = false): void
    {
        $usualName = self::cleanName($usualName);
        if ($usualName === '' || $usualName === $this->groupName($group)) {
            return;
        }
        $group->setEncryptedName($this->encryption->encrypt($usualName) ?? '');
        // Nom saisi manuellement: exclu des renommages automatiques.
        $group->setNameByUser(!$byMachine);
        unset($this->groups[(int) $group->getUser()?->getId()]);
    }

    /**
     * Reunit les fiches du meme article quand c'est sur, propose les autres rapprochements, et archive les types de
     * produit qui ne regroupent plus rien.
     *
     * @param list<array{0: CourseProduct, 1: CourseProduct, 2: string}> $hints paires signalees par la recherche (meme article sous deux libelles), avec la raison
     * @return array{merged: int, proposed: int, withdrawn: int}
     */
    public function organize(User $user, array $hints = []): array
    {
        $this->entityManager->flush();
        $purchases = $this->lines->countConfirmedByProduct($user);
        $active = $this->products->findActiveForUser($user);
        $merged = 0;
        $proposed = 0;

        // 1. Fiches surement identiques: meme code-barres lu sur un ticket des deux cotes, ou meme type de produit,
        //    meme marque et meme contenance. Un code-barres que la fiche tient d'ailleurs (la recherche de Claude, par
        //    exemple) ne suffit pas a reunir d'office: ce rapprochement est seulement propose.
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
            // Un type de produit est large (« Chocolat en tablette », « Bonbons gélifiés »): meme marque et meme contenu
            // ne suffisent pas a dire que deux fiches sont le meme article. Il faut aussi la meme precision, ecrite des
            // deux cotes; sans elle, le rapprochement est seulement propose (plus bas).
            if ($product->getGroup() !== null && $brand !== '' && $product->getPackageQuantity() !== null && $product->getContentUnit() !== null && $product->getResearchConfidence() === 'high' && $this->precision($product) !== null) {
                // La precision (« râpé », « en bloc ») et le nombre d'unites du paquet distinguent deux articles: ils font partie de la cle.
                $buckets[sprintf('same:%d:%s:%s:%s:%s:%s', $product->getGroup()->getId() ?? spl_object_id($product->getGroup()), $brand, rtrim(rtrim(number_format($product->getPackageQuantity(), 3, '.', ''), '0'), '.'), $product->getContentUnit(), self::key((string) $this->precision($product)), (string) ($product->getUnitCount() ?? ''))][] = $product;
            }
        }
        // Deux fiches declarees distinctes en reponse a une proposition (rien a voir, declinaison, format) ne sont
        // jamais reunies d'office, meme si tous leurs renseignements finissent par coincider. La reponse donnee pour
        // une fiche reprise vaut pour la fiche gardee: les reponses se relisent apres chaque reunion.
        $answers = function () use ($user): array {
            $apart = [];
            foreach ($this->suggestions->pairsAnswered($user, CourseProductMergeSuggestion::APART) as [$one, $two]) {
                $apart[min($one, $two) . ':' . max($one, $two)] = true;
            }

            return $apart;
        };
        $apart = $answers();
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
                if (isset($apart[min((int) $source->getId(), (int) $target->getId()) . ':' . max((int) $source->getId(), (int) $target->getId())])) {
                    continue;
                }
                $this->productManager->merge($user, $source, $target);
                $apart = $answers();
                $gone[spl_object_id($source)] = true;
                ++$merged;
            }
        }

        // 2. Rapprochements a proposer: ce que la recherche a signale, et les fiches du meme type de produit et de la
        //    meme marque dont la contenance manque d'un cote.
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
                    // Deux precisions donnees et differentes (« râpé », « en bloc ») sont deux articles aussi.
                    [$precisionA, $precisionB] = [self::key((string) $this->precision($same[$i])), self::key((string) $this->precision($same[$j]))];
                    if ($precisionA !== '' && $precisionB !== '' && $precisionA !== $precisionB) {
                        continue;
                    }
                    $pairs[] = [$same[$i], $same[$j], sprintf('Même type de produit (« %s ») et même marque (%s).', (string) $this->usualName($same[$i]), (string) $this->brand($same[$i]))];
                }
            }
        }
        // Fiches que leurs libelles de ticket rapprochent (meme enseigne et libelles presque identiques, ou meme type
        // et libelles proches): proposees, jamais reunies d'office.
        foreach ($this->duplicates->pairs($user) as $pair) {
            $pairs[] = $pair;
        }
        $proposed = count($this->propose($user, $pairs, $purchases, $gone, false));
        // Les propositions encore en attente que les regles en vigueur ne font pas (une precision ou une marque ecrite
        // depuis, une fiche archivee ou reunie a l'instant) sont retirees: elles ne reviennent pas.
        $withdrawn = count($this->reviewPending($user));

        // 3. Un type de produit qui ne regroupe plus aucun produit est archive.
        $used = [];
        foreach ($this->products->findActiveForUser($user) as $product) {
            if ($product->getGroup() !== null) {
                $used[$product->getGroup()->getId() ?? spl_object_id($product->getGroup())] = true;
            }
        }
        foreach ($this->groupRepository->findActiveForUser($user) as $group) {
            if (isset($used[$group->getId()])) {
                continue;
            }
            // Des lignes de liste ou des prix du jour le designent encore: ils suivent ses articles, ou le type reste en
            // service (rien n'est choisi quand ses articles sont partis vers plusieurs types: app:courses:repair-list-lines les montre).
            $pointers = $this->succession->pointers($group);
            if ($pointers['items'] !== [] || $pointers['observations'] !== []) {
                $destinations = $this->succession->destinations($user, $group);
                if (count($destinations) !== 1 || $destinations[0]['type'] === null) {
                    continue;
                }
                $this->succession->repoint($user, $group, $destinations[0]['type']);
            }
            $group->archive();
        }
        unset($this->groups[(int) $user->getId()]);
        $this->entityManager->flush();
        if ($merged > 0 || $proposed > 0) {
            $this->auditLogger->record($user, 'courses.catalogue.organize', 'course_product', '', ['merged' => $merged, 'proposed' => $proposed]);
        }

        return ['merged' => $merged, 'proposed' => $proposed, 'withdrawn' => $withdrawn];
    }

    /**
     * Revoit les propositions en attente avec les regles en vigueur (CourseSuggestionRules::withdrawal()) et retire
     * d'office celles qu'elles excluent: une fiche archivee, deux marques donnees et differentes, deux precisions
     * donnees et differentes (deux gouts, deux parfums, deux tailles).
     *
     * Une paire qui porte le meme code-barres reste proposee; deux contenus connus et differents aussi (signales a
     * l'ecran). Une paire retiree n'est jamais reproposee.
     *
     * @param bool $dryRun vrai: rend ce qui serait retire, sans rien ecrire
     *
     * @return list<array{suggestion: CourseProductMergeSuggestion, source: CourseProduct, target: CourseProduct, reason: string}>
     */
    public function reviewPending(User $user, bool $dryRun = false): array
    {
        $withdrawn = [];
        foreach ($this->suggestions->findAllPendingForUser($user) as $suggestion) {
            [$source, $target] = [$suggestion->getProduct(), $suggestion->getTarget()];
            if ($source === null || $target === null) {
                continue;
            }
            $why = CourseSuggestionRules::withdrawal($this->facts($source), $this->facts($target));
            if ($why === null) {
                continue;
            }
            $withdrawn[] = ['suggestion' => $suggestion, 'source' => $source, 'target' => $target, 'reason' => match ($why) {
                CourseSuggestionRules::WITHDRAW_ARCHIVED => $source->isArchived() && $target->isArchived() ? 'les deux fiches sont archivées' : 'une des deux fiches est archivée',
                CourseSuggestionRules::WITHDRAW_BRAND => sprintf('deux marques différentes (« %s » et « %s »)', (string) $this->brand($source), (string) $this->brand($target)),
                default => sprintf('deux précisions différentes (« %s » et « %s ») : ce sont deux déclinaisons', (string) $this->precision($source), (string) $this->precision($target)),
            }];
            if (!$dryRun) {
                $suggestion->close(CourseProductMergeSuggestion::STATUS_WITHDRAWN);
            }
        }
        if (!$dryRun && $withdrawn !== []) {
            $this->auditLogger->record($user, 'courses.catalogue.review', 'course_product', '', ['withdrawn' => count($withdrawn)]);
            $this->entityManager->flush();
        }

        return $withdrawn;
    }

    /**
     * Ce que les regles des rapprochements regardent d'une fiche.
     *
     * @return array{brand: ?string, precision: ?string, barcode: ?string, archived: bool}
     */
    private function facts(CourseProduct $product): array
    {
        return ['brand' => $this->brand($product), 'precision' => $this->precision($product), 'barcode' => $product->getBarcode(), 'archived' => $product->isArchived()];
    }

    /**
     * Propose de reunir les fiches que leurs libelles de ticket rapprochent (App\Service\Course\CourseDuplicateFinder),
     * sans rien reunir.
     *
     * Un nouvel appel ne repropose ni une paire deja proposee ni une paire deja refusee.
     *
     * @param bool $dryRun vrai: rend ce qui serait propose, sans rien ecrire
     *
     * @return list<array{source: CourseProduct, target: CourseProduct, reason: string}> la fiche reprise, la fiche gardee (la plus achetee) et la raison
     */
    public function proposeDuplicates(User $user, bool $dryRun = false): array
    {
        $proposed = $this->propose($user, $this->duplicates->pairs($user), $this->lines->countConfirmedByProduct($user), [], $dryRun);
        if (!$dryRun && $proposed !== []) {
            $this->auditLogger->record($user, 'courses.catalogue.organize', 'course_product', '', ['merged' => 0, 'proposed' => count($proposed)]);
            $this->entityManager->flush();
        }

        return $proposed;
    }

    /**
     * Enregistre des propositions de rapprochement, une par paire, sauf pour une paire deja proposee (ou
     * deja refusee) et pour une fiche archivee ou reunie entre-temps.
     *
     * @param list<array{0: CourseProduct, 1: CourseProduct, 2: string}> $pairs
     * @param array<int, int>                                            $purchases achats confirmes par identifiant de produit
     * @param array<int, true>                                           $gone      fiches reunies a l'instant, par spl_object_id
     *
     * @return list<array{source: CourseProduct, target: CourseProduct, reason: string}>
     */
    private function propose(User $user, array $pairs, array $purchases, array $gone, bool $dryRun): array
    {
        $proposed = [];
        $seen = [];
        foreach ($pairs as [$a, $b, $reason]) {
            $key = min(spl_object_id($a), spl_object_id($b)) . ':' . max(spl_object_id($a), spl_object_id($b));
            if ($a === $b || isset($seen[$key]) || isset($gone[spl_object_id($a)]) || isset($gone[spl_object_id($b)]) || $a->isArchived() || $b->isArchived() || $this->suggestions->existsForPair($user, $a, $b)) {
                continue;
            }
            // Quelle que soit l'origine de la paire (libelles, meme marque, recherche de Claude): deux marques ou deux
            // precisions donnees et differentes sont deux articles. Elle n'est pas proposee.
            if (CourseSuggestionRules::withdrawal($this->facts($a), $this->facts($b)) !== null) {
                continue;
            }
            $seen[$key] = true;
            // La fiche la plus achetee est gardee; a egalite, la premiere de la paire.
            [$target, $source] = ($purchases[$a->getId()] ?? 0) >= ($purchases[$b->getId()] ?? 0) ? [$a, $b] : [$b, $a];
            $proposed[] = ['source' => $source, 'target' => $target, 'reason' => $reason];
            if (!$dryRun) {
                $this->entityManager->persist((new CourseProductMergeSuggestion())->setUser($user)->setProduct($source)->setTarget($target)->setEncryptedReason($this->encryption->encrypt($reason) ?? ''));
                $this->entityManager->flush();
            }
        }

        return $proposed;
    }

    /**
     * Accepte une proposition: la fiche est reprise par l'autre.
     *
     * Quand la reunion n'est plus possible (une des deux fiches a ete archivee ou reunie ailleurs entre-temps), la
     * proposition est close sans etre notee « acceptee », et l'appelant le sait.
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

    /**
     * « Déclinaison différente » (meme produit, autre gout, parfum ou taille) ou « Format différent » (meme produit,
     * autre contenu de paquet): les deux articles restent, chacun avec ses prix, et la paire n'est plus proposee.
     *
     * Deux declinaisons se retrouvent par App\Service\Course\CourseVariants.
     *
     * @return bool vrai si la reponse a ete enregistree (la proposition etait en attente)
     */
    public function keepApart(CourseProductMergeSuggestion $suggestion, string $status): bool
    {
        if (!$suggestion->isPending() || !in_array($status, [CourseProductMergeSuggestion::STATUS_VARIANT, CourseProductMergeSuggestion::STATUS_FORMAT], true)) {
            return false;
        }
        $suggestion->close($status);

        return true;
    }

    public function reason(CourseProductMergeSuggestion $suggestion): string
    {
        return $this->encryption->decrypt($suggestion->getEncryptedReason());
    }

    /** @return array<string, CourseProductGroup> types en service, par nom; un type archive depuis la lecture (son dernier article l'a quitte) n'y est plus */
    private function groupsOf(User $user): array
    {
        $id = (int) $user->getId();
        if (!isset($this->groups[$id])) {
            $this->groups[$id] = [];
            foreach ($this->groupRepository->findActiveForUser($user) as $group) {
                $this->groups[$id][self::key($this->groupName($group))] ??= $group;
            }
        }

        return $this->groups[$id] = array_filter($this->groups[$id], static fn (CourseProductGroup $group): bool => !$group->isArchived());
    }

    private static function sameOrUnknownContent(CourseProduct $a, CourseProduct $b): bool
    {
        if ($a->getPackageQuantity() === null || $b->getPackageQuantity() === null || $a->getContentUnit() === null || $b->getContentUnit() === null) {
            return true;
        }
        $converted = CourseUnits::convert((float) $b->getPackageQuantity(), $b->getContentUnit(), $a->getContentUnit());

        return $converted !== null && abs($converted - (float) $a->getPackageQuantity()) < 0.0005;
    }

    /** Type de produit presentable: espaces reduits, premiere lettre en majuscule, 120 caracteres au plus. */
    public static function cleanName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        $name = mb_substr($name, 0, 120);

        return $name === '' ? '' : mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
    }

    /** Cle de comparaison de deux noms: sans majuscule, sans accent, espaces reduits. */
    public static function key(string $name): string
    {
        // Table de correspondance explicite: iconv ne translittere pas de la meme facon d'une machine a l'autre.
        // Minuscules et espaces reduits d'abord: « × » doit encore etre la pour devenir « x » (la regle des alias,
        // CourseStoreAlias::normalize(), en ferait un espace).
        $name = strtr(mb_strtolower(trim(preg_replace('/\s+/', ' ', $name) ?? '')), [
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ç' => 'c', 'î' => 'i', 'ï' => 'i',
            'ô' => 'o', 'ö' => 'o', 'û' => 'u', 'ù' => 'u', 'ü' => 'u', 'ß' => 'ss', 'œ' => 'oe', 'æ' => 'ae', '×' => 'x',
        ]);

        return trim(preg_replace('/[^a-z0-9]+/', ' ', $name) ?? '');
    }
}
