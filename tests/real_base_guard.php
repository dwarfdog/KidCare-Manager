<?php

/**
 * Refuse de lancer une suite sur la base de l'application (dossier bdd/): les tests suppriment et recreent toutes les
 * tables, et rangent les fichiers des tickets a cote de la base.
 *
 * A inclure une fois l'environnement lu.
 */
$database = str_replace('\\', '/', (string) ($_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL')));
if (preg_match('~/bdd/~i', $database) === 1) {
    fwrite(\STDERR, "Base refusée : DATABASE_URL désigne le dossier bdd/ de l'application, que les tests effaceraient. Donnez-leur une autre base (var/test.db).\n");
    exit(1);
}
