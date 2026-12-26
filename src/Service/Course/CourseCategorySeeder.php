<?php

namespace App\Service\Course;

use App\Entity\BankCategory;
use App\Entity\CourseCategory;
use App\Entity\User;
use App\Repository\BankCategoryRepository;
use App\Repository\CourseCategoryRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Familles de Courses fournies par l'application, chacune rattachee a une App\Entity\BankCategory: celle par defaut
 * (App\Service\Course\CourseBankFallback) pour l'alimentaire, sinon celle definie dans BANK_PARENTS.
 * Premiere initialisation (compte sans aucune famille, active ou archivee): les categories de la Banque absentes sont
 * creees. Ensuite, aucune creation dans la Banque: une famille dont la categorie attendue n'existe pas sous son nom, ou
 * existe en double, est rendue par pending() et rattachee par attach() a la categorie choisie.
 */
final class CourseCategorySeeder
{
    private const DEFAULTS = [
        ['Fruits & Légumes', '#65a30d', 'apple-whole'],
        ['Viandes & Poissons', '#dc2626', 'drumstick-bite'],
        ['Crèmerie & Produits laitiers', '#0891b2', 'cheese'],
        ['Épicerie salée', '#ea580c', 'jar'],
        ['Épicerie sucrée', '#d97706', 'cookie'],
        ['Boissons', '#2563eb', 'bottle-water'],
        ['Surgelés', '#0ea5e9', 'snowflake'],
        ['Hygiène & Beauté', '#db2777', 'pump-soap'],
        ['Entretien & Maison', '#475569', 'spray-can-sparkles'],
        ['Bébé', '#f472b6', 'baby'],
        ['Animalerie', '#a16207', 'paw'],
        [CourseCategory::CATCH_ALL, '#64748b', 'shopping-basket'],
    ];

    /**
     * Categories non alimentaires (tickets Gifi, Kik, Action, Stokomani).
     */
    private const EXTRAS = [
        ['Vêtements', '#7c3aed', 'shirt'],
        ['Maison & Décoration', '#0d9488', 'couch'],
        ['Jouets & Loisirs', '#e11d48', 'puzzle-piece'],
        ['Papeterie', '#4f46e5', 'pen'],
        ['Bricolage & Jardin', '#16a34a', 'screwdriver-wrench'],
        ['Sport', '#0369a1', 'person-running'],
    ];

    /**
     * Categorie de la Banque de chaque famille non alimentaire: nom, puis couleur et icone utilisees a la premiere
     * initialisation si elle est absente. Les autres familles vont dans la categorie par defaut.
     */
    private const BANK_PARENTS = [
        'Hygiène & Beauté' => ['Hygiène- Produits d\'entretien', '#db2777', 'pump-soap'],
        'Entretien & Maison' => ['Hygiène- Produits d\'entretien', '#db2777', 'pump-soap'],
        'Bébé' => ['Enfants', '#db2777', 'baby'],
        'Animalerie' => ['Animaux', '#a16207', 'paw'],
        CourseCategory::CATCH_ALL => ['À classer', '#64748b', 'circle-question'],
        'Vêtements' => ['Habillement / Chaussures', '#7c3aed', 'shirt'],
        'Maison & Décoration' => ['Maison & Décoration', '#0d9488', 'couch'],
        'Jouets & Loisirs' => ['Loisirs', '#9333ea', 'ticket'],
        'Papeterie' => ['Papeterie', '#4f46e5', 'pen'],
        'Bricolage & Jardin' => ['Bricolage & Jardin', '#16a34a', 'screwdriver-wrench'],
        'Sport' => ['Sport', '#0369a1', 'person-running'],
    ];

    public function __construct(
        private readonly CourseCategoryRepository $categoryRepository,
        private readonly BankCategoryRepository $bankCategoryRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseBankFallback $fallback,
    ) {
    }

    public function ensureForUser(User $user): void
    {
        $parent = $this->fallback->retain($user);
        if ($parent === null) {
            // Aucune categorie par defaut active: ni creation ni rattachement.
            return;
        }

        if (!$this->isFirstSetup($user)) {
            // Enregistre la reference inscrite par retain(), meme sans famille a ajouter.
            $this->entityManager->flush();
            $this->ensureExtras($user, $parent);

            return;
        }

        $created = [];
        foreach ([...self::DEFAULTS, ...self::EXTRAS] as [$name, $color, $icon]) {
            $target = self::bankTarget($name);
            $category = (new CourseCategory())
                ->setUser($user)
                ->setName($name)
                ->setParentCategory($target === null ? $parent : $created[$target[0]] ??= $this->setupBankCategory($user, $target))
                ->setColor($color)
                ->setIcon($icon)
                ->setDefault(true);

            $this->entityManager->persist($category);
        }

        $this->entityManager->flush();
    }

    /**
     * Rattache les familles fournies a leur categorie de la Banque (voir BANK_PARENTS) lorsqu'elle existe en un seul
     * exemplaire actif. Seules les familles dont la categorie est archivee sont concernees: un rattachement a une
     * categorie active, meme different de celui par defaut, est exclu du traitement. Aucune categorie n'est creee.
     *
     * @return list<array{category: string, from: string, to: string, family: CourseCategory, previous: ?BankCategory}> rattachements modifies; previous: categorie d'avant
     */
    public function remap(User $user): array
    {
        $changes = [];
        foreach ($this->unattachedFamilies($user) as $category) {
            $target = self::bankTarget($category->getName());
            $parent = $target === null ? null : $this->expected($user, $target[0]);
            if ($parent === null) {
                continue;
            }
            $changes[] = ['category' => $category->getName(), 'from' => (string) $category->getParentCategory()?->getName(), 'to' => $parent->getName(), 'family' => $category, 'previous' => $category->getParentCategory()];
            $category->setParentCategory($parent);
        }
        $this->entityManager->flush();

        return $changes;
    }

    /**
     * Familles fournies dont la categorie de la Banque reste a choisir: celles a ajouter au compte et celles dont la
     * categorie est archivee, quand la categorie attendue est introuvable sous son nom ou en double.
     *
     * @return list<array{family: string, expected: string, reason: string, new: bool}> new: famille absente du compte
     */
    public function pending(User $user): array
    {
        if ($this->isFirstSetup($user)) {
            return [];
        }
        $candidates = array_map(static fn (CourseCategory $family): array => [$family->getName(), false], $this->unattachedFamilies($user));
        $candidates = [...$candidates, ...array_map(static fn (array $extra): array => [$extra[0], true], $this->missingExtras($user))];
        $pending = [];
        foreach ($candidates as [$name, $new]) {
            $target = self::bankTarget($name);
            if ($target === null) {
                continue;
            }
            $count = count($this->bankCategoryRepository->findActiveNamed($user, $target[0]));
            if ($count !== 1) {
                $pending[] = [
                    'family' => $name,
                    'expected' => $target[0],
                    'reason' => sprintf($count === 0 ? 'aucune catégorie en service ne porte le nom « %s » dans la Banque' : 'plusieurs catégories en service portent le nom « %s » dans la Banque', $target[0]),
                    'new' => $new,
                ];
            }
        }

        return array_values(CourseOrder::sort($pending, static fn (array $row): string => $row['family']));
    }

    /** @return list<string> une phrase par famille rendue par pending(), pour la sortie des commandes */
    public function pendingNotices(User $user): array
    {
        return array_map(static fn (array $row): string => sprintf(
            'Courses : famille « %s » (compte n° %d) : %s. Rien n\'a été créé : choisissez sa catégorie dans Courses, « Familles et sous-catégories ».',
            $row['family'],
            (int) $user->getId(),
            $row['reason'],
        ), $this->pending($user));
    }

    /**
     * Rattache une famille rendue par pending() a la categorie donnee, en l'ajoutant au compte si elle en est absente.
     * L'enregistrement (flush) revient a l'appelant.
     *
     * @return bool false si cette famille n'est pas (ou plus) a rattacher
     */
    public function attach(User $user, string $family, BankCategory $category): bool
    {
        $row = array_values(array_filter($this->pending($user), static fn (array $row): bool => $row['family'] === $family))[0] ?? null;
        if ($row === null) {
            return false;
        }
        if ($row['new']) {
            foreach ($this->missingExtras($user) as [$name, $color, $icon]) {
                if ($name === $family) {
                    $this->addExtra($user, $name, $color, $icon, $category);
                }
            }
        } else {
            foreach ($this->unattachedFamilies($user) as $existing) {
                if ($existing->getName() === $family) {
                    $existing->setParentCategory($category);
                }
            }
        }

        return true;
    }

    /**
     * Familles sans categorie de la Banque active et sans categorie attendue connue de l'application.
     *
     * @return list<string>
     */
    public function unattached(User $user): array
    {
        $names = [];
        foreach ($this->unattachedFamilies($user) as $category) {
            if (self::bankTarget($category->getName()) === null) {
                $names[] = $category->getName();
            }
        }
        usort($names, CourseOrder::compare(...));

        return $names;
    }

    /** Compte sans aucune famille, active ou archivee. */
    private function isFirstSetup(User $user): bool
    {
        return $this->categoryRepository->countForUser($user) === 0;
    }

    /** @return list<CourseCategory> familles actives sans categorie de la Banque, ou dont la categorie est archivee */
    private function unattachedFamilies(User $user): array
    {
        return array_values(array_filter($this->categoryRepository->findActiveForUser($user), static fn (CourseCategory $family): bool => $family->getParentCategory()?->isArchived() ?? true));
    }

    /**
     * Les noms se comparent sans accent ni majuscule: une famille par defaut peut etre ecrite sans accents
     * ("Epicerie salee").
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    private static function bankTarget(string $courseName): ?array
    {
        $key = CourseChains::fold($courseName);
        foreach (self::BANK_PARENTS as $name => $target) {
            if (CourseChains::fold($name) === $key) {
                return $target;
            }
        }

        return null;
    }

    /** Unique categorie active de la Banque portant ce nom, ou null. */
    private function expected(User $user, string $name): ?BankCategory
    {
        $named = $this->bankCategoryRepository->findActiveNamed($user, $name);

        return count($named) === 1 ? $named[0] : null;
    }

    /**
     * Premiere initialisation: categorie active de ce nom, sinon creee.
     *
     * @param array{0: string, 1: string, 2: string} $target nom, couleur et icone
     */
    private function setupBankCategory(User $user, array $target): BankCategory
    {
        [$name, $color, $icon] = $target;
        $existing = $this->bankCategoryRepository->findActiveNamed($user, $name)[0] ?? null;
        if ($existing !== null) {
            return $existing;
        }
        $category = (new BankCategory())->setUser($user)->setName($name)->setType(BankCategory::TYPE_EXPENSE)->setColor($color)->setIcon($icon);
        $this->entityManager->persist($category);

        return $category;
    }

    /**
     * Familles non alimentaires absentes du compte. Une famille de ce nom deja presente, meme archivee, n'est pas
     * ajoutee.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function missingExtras(User $user): array
    {
        $existing = [];
        foreach ($this->categoryRepository->findBy(['user' => $user]) as $category) {
            $existing[CourseChains::fold($category->getName())] = true;
        }

        return array_values(array_filter(self::EXTRAS, static fn (array $extra): bool => !isset($existing[CourseChains::fold($extra[0])])));
    }

    /** Ajoute les familles absentes dont la categorie de la Banque existe; les autres sont rendues par pending(). */
    private function ensureExtras(User $user, BankCategory $parent): void
    {
        $added = false;
        foreach ($this->missingExtras($user) as [$name, $color, $icon]) {
            $target = self::bankTarget($name);
            $bank = $target === null ? $parent : $this->expected($user, $target[0]);
            if ($bank !== null) {
                $this->addExtra($user, $name, $color, $icon, $bank);
                $added = true;
            }
        }
        if ($added) {
            $this->entityManager->flush();
        }
    }

    private function addExtra(User $user, string $name, string $color, string $icon, BankCategory $parent): void
    {
        $this->entityManager->persist((new CourseCategory())->setUser($user)->setName($name)->setParentCategory($parent)->setColor($color)->setIcon($icon)->setDefault(true));
    }
}
