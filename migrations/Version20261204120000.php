<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Courses: les libelles appris (alias de produits et de magasins) ne tiennent plus compte ni des accents ni
 * de la ponctuation. « Crème UHT 18% » et « CREME UHT 18 % » deviennent le meme libelle, « COCA-COLA » et
 * « COCA COLA » aussi. La regle est celle de App\Entity\CourseStoreAlias::normalize(), recopiee ici pour
 * que la migration reste la meme si le code change: accents retires, tout signe qui n'est ni une lettre ni
 * un chiffre devient un espace, minuscules.
 *
 * Deux alias d'un meme magasin qui deviennent identiques:
 *  - vers le meme produit (ou, pour les magasins, vers le meme magasin): le plus ancien est garde;
 *  - vers deux produits differents: la base n'en accepte qu'un. Le choix n'est pas fait ici: il est ecrit
 *    dans DECISIONS (decisions de l'utilisateur du 04/12/2026). Un cas qui n'y figure pas arrete la
 *    migration AVANT toute ecriture, avec la liste des cas a trancher.
 *
 * Les tickets, leurs lignes et les produits ne sont pas touches: seuls les alias le sont.
 */
final class Version20261204120000 extends AbstractMigration
{
    /**
     * Alias de produits qui deviennent identiques dans un meme magasin en designant deux produits:
     * [alias garde, alias retire, produit de l'alias garde, produit de l'alias retire].
     */
    private const DECISIONS = [
        [6, 83, 6, 83],
        [67, 126, 67, 126],
        [110, 140, 110, 140],
        [123, 144, 123, 144],
        [308, 339, 297, 328],
        [325, 390, 314, 379],
        [327, 380, 316, 369],
        [443, 444, 431, 432],
    ];

    public function getDescription(): string
    {
        return 'Courses: libelles appris compares sans accents ni ponctuation (alias de produits et de magasins recalcules).';
    }

    public static function normalize(string $label): string
    {
        $plain = \Normalizer::normalize($label, \Normalizer::FORM_D);
        $plain = preg_replace('/\p{M}+/u', '', is_string($plain) ? $plain : $label) ?? $label;
        $plain = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $plain) ?? $plain;

        return mb_strtolower(trim($plain));
    }

    public function up(Schema $schema): void
    {
        $delete = ['course_product_alias' => [], 'course_store_alias' => []];
        $update = ['course_product_alias' => [], 'course_store_alias' => []];
        $unknown = [];

        // Alias de produits: un seul par compte, magasin et libelle.
        $groups = [];
        foreach ($this->connection->fetchAllAssociative('SELECT id, user_id, store_id, product_id, normalized_label FROM course_product_alias ORDER BY id') as $row) {
            $label = self::normalize((string) $row['normalized_label']);
            if ($label === '') {
                // Un libelle fait de signes seulement ne designe rien: laisse tel quel, il ne sert plus.
                continue;
            }
            $groups[$row['user_id'] . '|' . $row['store_id'] . '|' . $label][] = $row + ['label' => $label];
        }
        foreach ($groups as $rows) {
            $kept = $rows[0];
            if (count($rows) > 1) {
                $products = array_values(array_unique(array_map(static fn (array $row): string => (string) $row['product_id'], $rows)));
                if (count($products) > 1) {
                    $decision = count($rows) === 2 ? self::decision($rows) : null;
                    if ($decision === null) {
                        $unknown[] = sprintf('magasin %s, libellé « %s » : %s', $rows[0]['store_id'], $rows[0]['label'], implode(' / ', array_map(static fn (array $row): string => sprintf('alias %s « %s » -> produit %s', $row['id'], $row['normalized_label'], $row['product_id']), $rows)));
                        continue;
                    }
                    $kept = $decision;
                }
                foreach ($rows as $row) {
                    if ($row['id'] !== $kept['id']) {
                        $delete['course_product_alias'][] = (int) $row['id'];
                    }
                }
            }
            if ($kept['label'] !== (string) $kept['normalized_label']) {
                $update['course_product_alias'][(int) $kept['id']] = $kept['label'];
            }
        }

        // Alias de magasins: la table n'a pas de contrainte d'unicite, mais un libelle ne doit designer qu'un magasin.
        $groups = [];
        foreach ($this->connection->fetchAllAssociative('SELECT id, user_id, store_id, normalized_label FROM course_store_alias ORDER BY id') as $row) {
            $label = self::normalize((string) $row['normalized_label']);
            if ($label === '') {
                continue;
            }
            $groups[$row['user_id'] . '|' . $label][] = $row + ['label' => $label];
        }
        foreach ($groups as $rows) {
            $stores = array_values(array_unique(array_map(static fn (array $row): string => (string) $row['store_id'], $rows)));
            if (count($stores) > 1) {
                // Deja possible avant cette migration pour deux libelles identiques: seuls les cas qu'elle cree arretent.
                if (count(array_unique(array_map(static fn (array $row): string => (string) $row['normalized_label'], $rows))) > 1) {
                    $unknown[] = sprintf('libellé de magasin « %s » : %s', $rows[0]['label'], implode(' / ', array_map(static fn (array $row): string => sprintf('alias %s « %s » -> magasin %s', $row['id'], $row['normalized_label'], $row['store_id']), $rows)));
                }
                continue;
            }
            foreach (array_slice($rows, 1) as $row) {
                $delete['course_store_alias'][] = (int) $row['id'];
            }
            if ($rows[0]['label'] !== (string) $rows[0]['normalized_label']) {
                $update['course_store_alias'][(int) $rows[0]['id']] = $rows[0]['label'];
            }
        }

        $this->abortIf($unknown !== [], sprintf(
            "%d libellé(s) deviendraient identiques en désignant deux produits ou deux magasins différents. Rien n'a été écrit. À trancher (DECISIONS, dans cette migration) :\n - %s",
            count($unknown),
            implode("\n - ", $unknown)
        ));

        // Les retraits d'abord: un alias garde peut prendre le libelle que portait l'alias retire.
        foreach ($delete as $table => $ids) {
            foreach ($ids as $id) {
                $this->addSql('DELETE FROM ' . $table . ' WHERE id = ?', [$id]);
            }
        }
        foreach ($update as $table => $labels) {
            foreach ($labels as $id => $label) {
                $this->addSql('UPDATE ' . $table . ' SET normalized_label = ? WHERE id = ?', [$label, $id]);
            }
        }
        if (array_filter($delete) === [] && array_filter($update) === []) {
            // Base neuve ou deja a jour: Doctrine attend au moins une requete.
            $this->addSql('SELECT 1');
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les anciens libellés (avec accents et ponctuation) ne se recalculent pas : pour revenir en arrière, restaurez la sauvegarde de la base faite avant cette migration.');
    }

    /**
     * @param list<array<string, mixed>> $rows deux alias qui deviennent identiques
     *
     * @return array<string, mixed>|null l'alias a garder, ou null si l'utilisateur n'a pas tranche ce cas
     */
    private static function decision(array $rows): ?array
    {
        foreach (self::DECISIONS as [$keptAlias, $droppedAlias, $keptProduct, $droppedProduct]) {
            foreach ([[$rows[0], $rows[1]], [$rows[1], $rows[0]]] as [$kept, $dropped]) {
                if ((int) $kept['id'] === $keptAlias && (int) $dropped['id'] === $droppedAlias && (int) $kept['product_id'] === $keptProduct && (int) $dropped['product_id'] === $droppedProduct) {
                    return $kept;
                }
            }
        }

        return null;
    }
}
