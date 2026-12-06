<?php

namespace App\Service\Course;

use App\Entity\CourseSubcategory;
use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseSubcategoryRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Sous-categories proposees pour les familles de produits creees par defaut. Elles ne sont posees
 * qu'une fois, pour un compte qui n'en a aucune; l'utilisateur les renomme, en ajoute ou en archive
 * ensuite a sa guise (Courses > Reglages > Familles et sous-categories).
 */
final class CourseSubcategorySeeder
{
    public const CATCH_ALL = 'Divers';

    /** Par nom de famille (compare sans accent ni majuscule). */
    private const DEFAULTS = [
        'Crèmerie & Produits laitiers' => ['Lait', 'Yaourts & Desserts lactés', 'Fromages', 'Crème & Beurre', 'Œufs'],
        'Épicerie sucrée' => ['Biscuits & Gâteaux', 'Chocolat', 'Bonbons & Confiseries', 'Petit-déjeuner & Céréales', 'Confitures & Pâtes à tartiner', 'Sucre, Farine & Pâtisserie', 'Compotes & Desserts', 'Café, Thé & Cacao'],
        'Épicerie salée' => ['Pâtes, Riz & Féculents', 'Conserves & Bocaux', 'Sauces & Condiments', 'Huiles, Vinaigres & Épices', 'Chips & Apéritif', 'Plats préparés & Soupes', 'Pain & Boulangerie'],
        'Viandes & Poissons' => ['Bœuf & Veau', 'Porc', 'Volaille', 'Charcuterie', 'Poissons & Fruits de mer', 'Traiteur'],
        'Fruits & Légumes' => ['Fruits', 'Légumes', 'Herbes & Aromates', 'Fruits secs & Graines'],
        'Boissons' => ['Eaux', 'Sodas & Boissons sucrées', 'Jus & Sirops', 'Bières & Cidres', 'Vins & Spiritueux'],
        'Entretien & Maison' => ['Lessive & Soin du linge', 'Vaisselle', 'Nettoyants', 'Papier & Essuie-tout', 'Sacs & Emballages'],
        'Hygiène & Beauté' => ['Douche & Bain', 'Cheveux', 'Dents', 'Soin du visage & du corps', 'Hygiène féminine', 'Papier toilette & Mouchoirs', 'Pharmacie & Premiers soins', 'Maquillage & Parfum'],
        'Bébé' => ['Couches', 'Lingettes & Soin', 'Repas & Lait'],
        'Animalerie' => ['Chiens', 'Chats', 'Autres animaux'],
        'Maison & Décoration' => ['Cuisine & Vaisselle', 'Décoration', 'Linge de maison', 'Rangement'],
        'Papeterie' => ['Écriture', 'Papier & Cahiers', 'Fournitures scolaires'],
        'Vêtements' => ['Femme', 'Homme', 'Enfant', 'Chaussures & Accessoires'],
        'Surgelés' => ['Glaces', 'Légumes & Fruits', 'Plats & Pizzas', 'Viandes & Poissons'],
        'Bricolage & Jardin' => ['Outillage & Quincaillerie', 'Jardin & Plantes', 'Électricité & Piles'],
        'Jouets & Loisirs' => ['Jouets', 'Jeux & Livres', 'Loisirs créatifs', 'Fêtes & Saisonnier'],
        'Sport' => ['Équipement', 'Vêtements de sport'],
    ];

    public function __construct(
        private readonly CourseCategoryRepository $categories,
        private readonly CourseSubcategoryRepository $subcategories,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @return int nombre de sous-categories creees (0 quand le compte en a deja) */
    public function seed(User $user): int
    {
        if ($this->subcategories->count(['user' => $user]) > 0) {
            return 0;
        }
        $defaults = [];
        foreach (self::DEFAULTS as $family => $names) {
            $defaults[CourseChains::fold($family)] = $names;
        }
        $created = 0;
        foreach ($this->categories->findActiveForUser($user) as $category) {
            $names = $defaults[CourseChains::fold($category->getName())] ?? null;
            if ($names === null) {
                continue;
            }
            foreach ([...$names, self::CATCH_ALL] as $position => $name) {
                $this->entityManager->persist((new CourseSubcategory())->setUser($user)->setCategory($category)->setName($name)->setPosition($position));
                ++$created;
            }
        }
        $this->entityManager->flush();

        return $created;
    }
}
