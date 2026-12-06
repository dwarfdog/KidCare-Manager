<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseProductAlias;
use App\Entity\CourseStore;
use App\Entity\CourseStoreAlias;
use App\Entity\User;
use App\Repository\CourseProductAliasRepository;
use App\Repository\CourseProductRepository;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Auto-association d'une ligne de ticket a un App\Entity\CourseProduct du catalogue. Un meme produit
 * peut porter un libelle different d'un magasin a l'autre (ex: "GELATINE VAHINE ST 9 FEUILLES" chez
 * Super U) : l'alias appris (App\Entity\CourseProductAlias) est donc rattache au magasin du ticket, pas
 * seulement a l'utilisateur. Si le magasin du ticket n'est pas encore identifie, on ne tente aucune
 * correspondance par alias (qui serait par nature specifique a un magasin non determine) et on retombe
 * uniquement sur la correspondance floue par nom de produit. Meme esprit que
 * App\Service\BankCategoryRuleMatcher (apprentissage par confirmation utilisateur, pas de ML) : reste un
 * simple assistant, l'ecran de relecture systematique permet toujours a l'utilisateur de corriger/creer
 * le bon produit.
 */
final class CourseProductMatcher
{
    public function __construct(
        private readonly CourseProductAliasRepository $aliases,
        private readonly CourseProductRepository $products,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @return array<int, array{product: CourseProduct, normalizedName: string}> */
    public function buildCatalog(User $user): array
    {
        $catalog = [];
        foreach ($this->products->findActiveForUser($user) as $product) {
            $catalog[] = [
                'product' => $product,
                'normalizedName' => CourseStoreAlias::normalize($this->encryption->decrypt($product->getEncryptedName())),
            ];
        }

        return $catalog;
    }

    /** @var array<string, CourseProductAlias> alias appris pendant la requete en cours, pas encore enregistres */
    private array $pending = [];

    /**
     * Correspondance sûre ou, a defaut, approchee (le nom d'un produit figure en mots entiers dans le
     * libelle, ou l'inverse). La correspondance approchee n'est qu'une proposition pour la relecture.
     *
     * @param array<int, array{product: CourseProduct, normalizedName: string}> $catalog
     */
    public function match(User $user, string $rawLabel, array $catalog, ?CourseStore $store, ?string $barcode = null): ?CourseProduct
    {
        $exact = $this->matchExact($user, $rawLabel, $catalog, $store, $barcode);
        if ($exact !== null) {
            return $exact;
        }
        $normalized = CourseStoreAlias::normalize($rawLabel);
        if ($normalized === '') {
            return null;
        }

        $best = null;
        $bestLength = 0;
        foreach ($catalog as $entry) {
            $name = $entry['normalizedName'];
            if ($name === '' || mb_strlen($name) < 3) {
                continue;
            }
            if ((self::containsWords($normalized, $name) || self::containsWords($name, $normalized)) && mb_strlen($name) > $bestLength) {
                $best = $entry['product'];
                $bestLength = mb_strlen($name);
            }
        }

        return $best;
    }

    /**
     * Correspondance sûre seulement: meme code-barres, libelle deja associe a un produit dans ce magasin,
     * ou nom de produit identique au libelle. C'est la seule admise quand un ticket est confirme sans relecture.
     *
     * @param array<int, array{product: CourseProduct, normalizedName: string}> $catalog
     */
    public function matchExact(User $user, string $rawLabel, array $catalog, ?CourseStore $store, ?string $barcode = null): ?CourseProduct
    {
        // Le code-barres identifie le produit sans ambiguite, quel que soit le libelle du magasin.
        if ($barcode !== null && $barcode !== '') {
            foreach ($catalog as $entry) {
                // « 0123456789012 » et « 123456789012 » sont le meme code.
                if (CourseBarcodeLookup::same((string) $entry['product']->getBarcode(), $barcode)) {
                    return $entry['product'];
                }
            }
        }

        $normalized = CourseStoreAlias::normalize($rawLabel);
        if ($normalized === '') {
            return null;
        }

        if ($store !== null) {
            $alias = $this->aliasFor($user, $store, $normalized);
            if ($alias !== null && $alias->getProduct() !== null && !$alias->getProduct()->isArchived()) {
                return $alias->getProduct();
            }
        }

        foreach ($catalog as $entry) {
            if ($entry['normalizedName'] !== '' && $entry['normalizedName'] === $normalized) {
                return $entry['product'];
            }
        }

        return null;
    }

    /**
     * Pour l'ecran de relecture: parmi des lignes deja rapprochees d'un produit, lesquelles ne le sont que
     * par ressemblance (« Lait » pour « CHOCOLAT AU LAIT 100G »), donc a verifier. Un rapprochement est sûr
     * par le code-barres, par un libelle deja associe a ce produit dans ce magasin, ou par un nom identique:
     * les memes regles que matchExact(). Les alias du magasin sont lus en une fois.
     *
     * @param array<int, array{label: string, product: ?CourseProduct, barcode: ?string}> $lines
     *
     * @return array<int, bool>
     */
    public function approximate(User $user, array $lines, ?CourseStore $store): array
    {
        $aliases = [];
        if ($store !== null && $store->getId() !== null && array_filter($lines, static fn (array $line): bool => $line['product'] !== null) !== []) {
            foreach ($this->aliases->findBy(['user' => $user, 'store' => $store]) as $alias) {
                $aliases[$alias->getNormalizedLabel()] = $alias->getProduct();
            }
        }
        $flags = [];
        foreach ($lines as $index => $line) {
            $product = $line['product'];
            if ($product === null) {
                $flags[$index] = false;
                continue;
            }
            $normalized = CourseStoreAlias::normalize($line['label']);
            $flags[$index] = !(
                ($line['barcode'] !== null && $line['barcode'] !== '' && CourseBarcodeLookup::same((string) $product->getBarcode(), $line['barcode']))
                || ($normalized !== '' && ($aliases[$normalized] ?? null) === $product)
                || CourseStoreAlias::normalize($this->encryption->decrypt($product->getEncryptedName())) === $normalized
            );
        }

        return $flags;
    }

    /** Alias magasin + libelle, y compris celui appris plus tot dans la meme requete. */
    private function aliasFor(User $user, CourseStore $store, string $normalized): ?CourseProductAlias
    {
        $pending = $this->pending[spl_object_id($store) . '|' . $normalized] ?? null;
        if ($pending !== null && $this->entityManager->contains($pending)) {
            return $pending;
        }

        // Un magasin qui vient d'etre cree n'a encore aucun alias en base.
        return $store->getId() !== null ? $this->aliases->findOneForUserStoreAndLabel($user, $store, $normalized) : null;
    }

    /**
     * Vrai si $needle figure dans $haystack en mots entiers: "lait" est dans "lait demi ecreme", pas dans
     * "laitue" ni dans "chocolait". Evite d'associer un libelle a un produit sur un simple morceau de mot.
     */
    public static function containsWords(string $haystack, string $needle): bool
    {
        return $needle !== '' && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($needle, '/') . '(?![\p{L}\p{N}])/u', $haystack) === 1;
    }

    /**
     * Enregistre/actualise l'alias magasin+libelle -> produit afin qu'un futur ticket du meme magasin
     * portant le meme libelle brut soit auto-associe.
     */
    public function learn(User $user, string $rawLabel, CourseProduct $product, CourseStore $store): void
    {
        $normalized = CourseStoreAlias::normalize($rawLabel);
        if ($normalized === '') {
            return;
        }

        // Le meme libelle peut figurer deux fois sur un ticket: l'alias n'est cree qu'une fois.
        $existing = $this->aliasFor($user, $store, $normalized);
        if ($existing !== null) {
            if ($existing->getProduct() !== $product) {
                $existing->setProduct($product);
            }

            return;
        }

        $alias = (new CourseProductAlias())
            ->setUser($user)
            ->setStore($store)
            ->setProduct($product)
            ->setNormalizedLabel($normalized);

        $this->entityManager->persist($alias);
        $this->pending[spl_object_id($store) . '|' . $normalized] = $alias;
    }
}
