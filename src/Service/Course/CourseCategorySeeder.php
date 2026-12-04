<?php

namespace App\Service\Course;

use App\Entity\BankCategory;
use App\Entity\CourseCategory;
use App\Entity\User;
use App\Repository\BankCategoryRepository;
use App\Repository\CourseCategoryRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Seede les sous-categories de courses par defaut, chacune rattachee a une App\Entity\BankCategory:
 * "Alimentation" pour ce qui se mange, et pour le reste la categorie de la Banque qui lui correspond
 * (voir BANK_PARENTS), creee si elle manque. L'utilisateur peut ensuite reassigner chaque
 * sous-categorie depuis l'ecran de gestion des categories Courses.
 * Clone de App\Service\BankCategorySeeder.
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
     * Categories non alimentaires, ajoutees en novembre 2026 (tickets Gifi, Kik, Action, Stokomani).
     */
    private const EXTRAS = [
        ['Vêtements', '#7c3aed', 'shirt'],
        ['Maison & Décoration', '#0d9488', 'couch'],
        ['Jouets & Loisirs', '#e11d48', 'puzzle-piece'],
        ['Papeterie', '#4f46e5', 'pen'],
        ['Bricolage & Jardin', '#16a34a', 'screwdriver-wrench'],
        ['Sport', '#0369a1', 'person-running'],
    ];

    private const PARENT_BANK_CATEGORY = 'Alimentation';

    /**
     * Categorie de la Banque de chaque categorie de Courses qui n'est pas de l'alimentation: nom, puis
     * couleur et icone de la categorie a creer si elle manque. Les autres vont dans "Alimentation".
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

    /** @var array<string, BankCategory> categories de la Banque creees et pas encore relisibles par nom, par utilisateur et nom */
    private array $created = [];

    /** Nombre de categories de la Banque creees depuis le debut: dit a remap() si un rattachement en a cree une. */
    private int $createdCount = 0;

    public function __construct(
        private readonly CourseCategoryRepository $categoryRepository,
        private readonly BankCategoryRepository $bankCategoryRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function ensureForUser(User $user): void
    {
        $parent = $this->bankCategoryRepository->findOneByName($user, self::PARENT_BANK_CATEGORY);
        if ($parent === null) {
            return;
        }

        if ($this->categoryRepository->countForUser($user) > 0) {
            $this->ensureExtras($user, $parent);

            return;
        }

        foreach ([...self::DEFAULTS, ...self::EXTRAS] as [$name, $color, $icon]) {
            $category = (new CourseCategory())
                ->setUser($user)
                ->setName($name)
                ->setParentCategory($this->bankParent($user, $name, $parent))
                ->setColor($color)
                ->setIcon($icon)
                ->setDefault(true);

            $this->entityManager->persist($category);
        }

        $this->entityManager->flush();
    }

    /**
     * Rattache les categories fournies par defaut a leur categorie de la Banque (voir BANK_PARENTS), en
     * creant dans la Banque celles qui manquent. Une categorie de Courses ajoutee ou renommee par
     * l'utilisateur n'est pas touchee.
     *
     * Decision du 04/12/2026: seules les familles sans categorie de la Banque, ou dont la categorie est
     * archivee, sont rattachees. Une famille deja rattachee a une categorie en service n'est plus jamais
     * deplacee: la base ne dit pas qui a choisi ce rattachement, et celui que l'utilisateur a fait a la
     * main sur l'ecran des familles (« Animalerie » vers « Alimentation ») etait remis au defaut.
     *
     * @return list<array{category: string, from: string, to: string, created: bool}> ce qui a change
     */
    public function remap(User $user): array
    {
        $fallback = $this->bankCategoryRepository->findOneByName($user, self::PARENT_BANK_CATEGORY);
        if ($fallback === null) {
            return [];
        }
        $changes = [];
        foreach ($this->categoryRepository->findActiveForUser($user) as $category) {
            if (self::bankTarget($category->getName()) === null) {
                continue;
            }
            $current = $category->getParentCategory();
            if ($current !== null && !$current->isArchived()) {
                continue;
            }
            $before = $this->createdCount;
            $parent = $this->bankParent($user, $category->getName(), $fallback);
            if ($category->getParentCategory() === $parent) {
                continue;
            }
            $changes[] = ['category' => $category->getName(), 'from' => (string) $category->getParentCategory()?->getName(), 'to' => $parent->getName(), 'created' => $this->createdCount > $before];
            $category->setParentCategory($parent);
        }
        $this->entityManager->flush();

        return $changes;
    }

    /**
     * Les noms se comparent sans accent ni majuscule: les familles par defaut ont ete creees sans accents
     * jusqu'en decembre 2026 ("Epicerie salee"), puis corrigees.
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

    /** Categorie de la Banque d'une categorie de Courses par defaut; creee si elle manque. */
    private function bankParent(User $user, string $courseName, BankCategory $fallback): BankCategory
    {
        $target = self::bankTarget($courseName);
        if ($target === null) {
            return $fallback;
        }
        [$name, $color, $icon] = $target;
        // Une categorie creee mais pas encore ecrite en base n'est pas retrouvee par son nom: elle est
        // gardee ici, par utilisateur. Elle n'est reprise que si Doctrine la suit toujours: apres un
        // clear(), l'objet garde ne vaut plus rien et la categorie se relit en base.
        $key = spl_object_id($user) . '|' . $name;
        $cached = $this->created[$key] ?? null;
        if ($cached !== null && (!$this->entityManager->contains($cached) || $cached->getUser() !== $user)) {
            unset($this->created[$key]);
            $cached = null;
        }
        $existing = $cached ?? $this->bankCategoryRepository->findOneByName($user, $name);
        if ($existing !== null) {
            return $existing;
        }
        $category = (new BankCategory())->setUser($user)->setName($name)->setType(BankCategory::TYPE_EXPENSE)->setColor($color)->setIcon($icon);
        $this->entityManager->persist($category);
        ++$this->createdCount;

        return $this->created[$key] = $category;
    }

    /**
     * Ajoute une fois les categories non alimentaires a un utilisateur qui a deja ses categories. Une
     * categorie de ce nom deja presente, meme archivee, n'est pas recreee: l'archiver suffit a s'en passer.
     */
    private function ensureExtras(User $user, BankCategory $parent): void
    {
        $existing = [];
        foreach ($this->categoryRepository->findBy(['user' => $user]) as $category) {
            $existing[CourseChains::fold($category->getName())] = true;
        }
        $added = false;
        foreach (self::EXTRAS as [$name, $color, $icon]) {
            if (isset($existing[CourseChains::fold($name)])) {
                continue;
            }
            $this->entityManager->persist((new CourseCategory())->setUser($user)->setName($name)->setParentCategory($this->bankParent($user, $name, $parent))->setColor($color)->setIcon($icon)->setDefault(true));
            $added = true;
        }
        if ($added) {
            $this->entityManager->flush();
        }
    }
}
