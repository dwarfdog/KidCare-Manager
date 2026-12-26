<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;

/**
 * Retour a la liste d'origine apres la modification, la creation, la suppression ou la fusion d'un produit: l'adresse
 * de retour (« back ») porte deja les filtres; elle recoit en plus « focus », le produit touche, que la page remet a
 * l'ecran, surligne un instant et au clavier (assets/lib/return_state.js).
 */
final class CourseReturn
{
    /**
     * Les seules pages qui savent lire « focus »: les listes de produits.
     *
     * Une fiche (« /courses/card/... ») reste telle quelle.
     */
    private const LISTS = '#^/courses(/products(/detail|/classify)?|/complete(/prices|/deposits)?|/shopping-lists/[0-9A-HJKMNP-TV-Z]{26})?/?$#';

    /**
     * @param string      $back adresse locale, deja verifiee
     * @param string|null $key  fiche ou se trouvait l'article (g... ou p...); par defaut celle ou il est maintenant
     */
    public static function to(string $back, CourseProduct $product, ?string $key = null): string
    {
        [$path, $query] = array_pad(explode('?', explode('#', $back, 2)[0], 2), 2, '');
        if (preg_match(self::LISTS, $path) !== 1) {
            return $back;
        }
        parse_str($query, $parameters);
        // L'article, puis sa fiche: la vue par type montre des fiches, les autres des articles.
        $parameters['focus'] = $product->getPublicId() . '.' . ($key ?? self::keyOf($product));

        return $path . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }

    public static function keyOf(CourseProduct $product): string
    {
        $group = $product->getGroup();

        return $group !== null && !$group->isArchived() ? 'g' . $group->getPublicId() : 'p' . $product->getPublicId();
    }
}
