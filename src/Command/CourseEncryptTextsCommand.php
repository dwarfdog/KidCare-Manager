<?php

namespace App\Command;

use App\Entity\CourseShoppingList;
use App\Entity\UserNotification;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseChains;
use App\Service\Course\CourseTextKey;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Reprise ponctuelle: chiffre les textes, les codes-barres, les positions et les images des Courses, et les
 * notifications, encore lisibles dans la base, a cote d'eux (colonnes ajoutees par Version20261224000000 et
 * Version20261224010000), et calcule les empreintes qui servent aux recherches.
 *
 * - Tout se fait dans une seule transaction, puis chaque valeur chiffree est relue et comparee: au moindre ecart, rien
 *   n'est garde. L'essai (--dry-run) fait exactement le meme travail, puis l'annule.
 * - La cle est d'abord prouvee sur des valeurs deja chiffrees; sinon la commande refuse.
 * - Elle se relance sans risque. Tant que l'application ecrit les colonnes lisibles, ce sont elles qui font foi;
 *   ensuite ce sont les colonnes chiffrees, et seules les valeurs qui manquent sont ajoutees.
 * - --clear-readable vide les colonnes lisibles une fois tout chiffre, juste avant la migration qui les retire.
 *
 * SQL direct, sans les entites: elle fonctionne avant et apres leur changement. Elle n'affiche que des nombres.
 */
#[AsCommand(name: 'app:courses:encrypt-texts', description: 'Chiffre les textes des Courses et des notifications encore lisibles dans la base.')]
final class CourseEncryptTextsCommand extends Command
{
    /** Par table: colonne lisible => colonne chiffree. */
    public const COLUMNS = [
        'course_shopping_list' => ['name' => 'encrypted_name', 'prices_note' => 'encrypted_prices_note'],
        // Les coordonnees tiennent dans une seule valeur: « latitude,longitude » (readable()).
        'course_store' => ['chain' => 'encrypted_chain', 'osm_ref' => 'encrypted_osm_ref', 'latitude' => 'encrypted_position'],
        'course_store_alias' => ['normalized_label' => 'encrypted_label'],
        'course_product_alias' => ['normalized_label' => 'encrypted_label'],
        'course_chain' => ['name' => 'encrypted_name'],
        'course_category' => ['name' => 'encrypted_name'],
        'course_subcategory' => ['name' => 'encrypted_name'],
        'course_offer' => ['note' => 'encrypted_note'],
        'course_settings' => ['search_places' => 'encrypted_search_places'],
        'course_receipt' => ['store_chain_guess' => 'encrypted_store_chain_guess', 'reading_format' => 'encrypted_reading_format', 'detected_payments' => 'encrypted_detected_payments', 'reading_notes' => 'encrypted_reading_notes', 'processing_errors' => 'encrypted_processing_errors'],
        'course_label_reading' => ['reading' => 'encrypted_reading'],
        'course_offline_action' => ['result' => 'encrypted_result'],
        'course_price_observation' => ['source_label' => 'encrypted_source_label', 'place_name' => 'encrypted_place_name', 'source_url' => 'encrypted_source_url'],
        'course_product' => ['image_url' => 'encrypted_image_url', 'research_url' => 'encrypted_research_url', 'compare_label' => 'encrypted_compare_label', 'barcode' => 'encrypted_barcode'],
        'course_receipt_line' => ['barcode' => 'encrypted_barcode'],
        'course_product_group' => ['compare_label' => 'encrypted_compare_label'],
        // Le contenu de l'image, sans son ecriture en base64: BankEncryptionService en refait une.
        'course_picture' => ['source_url' => 'encrypted_source_url', 'data' => 'encrypted_data'],
        'course_receipt_format' => ['name' => 'encrypted_name', 'detect_text' => 'encrypted_detect_text', 'config' => 'encrypted_config'],
        'course_import_profile' => ['name' => 'encrypted_name', 'mapping' => 'encrypted_mapping'],
        self::NOTIFICATIONS => ['title' => 'encrypted_title', 'message' => 'encrypted_message'],
    ];

    /** Table convertie seulement si ses colonnes chiffrees existent (Version20261224040000); sinon elle est ignoree. */
    private const NOTIFICATIONS = 'user_notification';

    /** Colonnes d'empreinte, par table. */
    public const KEYS = ['course_store_alias' => 'label_key', 'course_product_alias' => 'label_key', 'course_chain' => 'name_key', 'course_line_hint' => 'hint_key', 'course_product' => 'barcode_key', 'course_receipt_line' => 'barcode_key'];

    /** Autres colonnes lisibles a vider: comprises dans une autre, ou dont seule l'empreinte est gardee. */
    public const ALSO_READABLE = ['course_store' => ['longitude'], 'course_chain' => ['chain_key'], 'course_line_hint' => ['chain_key', 'label_hash']];

    /** Listes et tableaux JSON vides: rien a chiffrer. */
    private const EMPTY = [null, '', '[]', '{}'];

    /** Valeurs deja chiffrees avant cette commande, pour prouver la cle. */
    private const PROOFS = ['bank_account' => 'encrypted_name', 'course_product' => 'encrypted_name', 'course_product_group' => 'encrypted_name', 'course_store' => 'encrypted_name', 'course_receipt' => 'encrypted_store_name_guess', 'course_receipt_line' => 'encrypted_raw_label'];

    /** @var array<string, array<string, array<string, mixed>>> colonnes de chaque table, par nom */
    private array $columns = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankEncryptionService $encryption,
        private readonly CourseTextKey $textKey,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Faire tout le travail et toutes les vérifications, puis tout annuler. Rien à chiffrer : cherche aussi d\'anciens textes restés lisibles dans le fichier de la base.');
        $this->addOption('clear-readable', null, InputOption::VALUE_NONE, 'Une fois tout chiffré et vérifié, vider les colonnes lisibles. Refusé tant que l\'application les écrit.');
        $this->addOption('first-encryption', null, InputOption::VALUE_NONE, 'Base qui n\'a encore aucune valeur chiffrée : accepter la clé BANK_ENCRYPTION_KEY de ce serveur sans preuve. Sans cette option, la commande refuse. Sans effet dès qu\'une valeur chiffrée existe : elle doit s\'ouvrir avec la clé.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $clear = (bool) $input->getOption('clear-readable');
        $this->columns = [];
        $readableRules = in_array('name', $this->entityManager->getClassMetadata(CourseShoppingList::class)->getColumnNames(), true);
        $tables = self::COLUMNS;
        if (!isset($this->columnsOf(self::NOTIFICATIONS)['encrypted_title'])) {
            unset($tables[self::NOTIFICATIONS]);
        }
        $notificationsReadable = isset($tables[self::NOTIFICATIONS]) && in_array('title', $this->entityManager->getClassMetadata(UserNotification::class)->getColumnNames(), true);

        foreach ($tables as $table => $columns) {
            foreach ($columns as $encrypted) {
                if (!isset($this->columnsOf($table)[$encrypted])) {
                    $io->error(sprintf('La colonne %s.%s n\'existe pas : lancez d\'abord les migrations Version20261224000000 et Version20261224010000. Rien n\'a été fait.', $table, $encrypted));

                    return Command::FAILURE;
                }
            }
        }
        if ($clear && ($readableRules || $notificationsReadable)) {
            $io->error('L\'application écrit encore les colonnes lisibles : elles ne peuvent pas être vidées. Rien n\'a été fait.');

            return Command::FAILURE;
        }

        $this->connection->beginTransaction();
        try {
            // Prend tout de suite le verrou d'ecriture: rien ne change entre la lecture et l'ecriture.
            $this->connection->executeStatement('UPDATE course_settings SET id = id WHERE 0');
            $proofs = $this->proveKey() ?: $this->proveKeyElsewhere();
            $rows = [];
            $problems = [];
            $todo = 0;
            foreach (array_keys($tables + self::KEYS) as $table) {
                [$lines, $wrong] = $this->convert($table, $table === self::NOTIFICATIONS ? $notificationsReadable : $readableRules);
                $rows = [...$rows, ...$lines];
                $problems = [...$problems, ...$wrong];
            }
            foreach ($rows as $row) {
                $todo += $row[2] + $row[3];
            }
            if ($todo > 0 && $proofs === 0 && !$input->getOption('first-encryption')) {
                throw new \RuntimeException('Aucune valeur déjà chiffrée dans la base : la clé ne peut pas être prouvée. Si c\'est normal (base d\'une version sans chiffrement), vérifiez que BANK_ENCRYPTION_KEY est la clé à garder et qu\'elle est notée hors de ce serveur, puis relancez avec --first-encryption.');
            }
            if ($problems !== []) {
                throw new \RuntimeException(implode("\n", array_slice($problems, 0, 20)) . (count($problems) > 20 ? sprintf("\n… et %d autre(s).", count($problems) - 20) : ''));
            }
            $cleared = $clear ? $this->clearReadable($tables) : 0;
            $dryRun ? $this->connection->rollBack() : $this->connection->commit();
        } catch (\Throwable $error) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $io->error('Rien n\'a été enregistré. ' . $error->getMessage());

            return Command::FAILURE;
        }

        $io->writeln($proofs > 0 || $todo === 0
            ? sprintf('Clé prouvée sur %d valeur(s) déjà chiffrée(s).', $proofs)
            : 'Aucune valeur chiffrée avant ce passage : la clé BANK_ENCRYPTION_KEY de ce serveur est acceptée sans preuve (--first-encryption).');
        $io->writeln($readableRules ? 'L\'application écrit encore les colonnes lisibles : elles font foi.' : 'L\'application écrit les colonnes chiffrées : elles font foi, seules les valeurs manquantes sont ajoutées.');
        if ($notificationsReadable && !$readableRules) {
            $io->writeln('Sauf pour les notifications : l\'application y écrit encore les colonnes lisibles, qui font foi.');
        }
        $io->table(['Colonne', 'Lignes', $dryRun ? 'À chiffrer' : 'Chiffrées', $dryRun ? 'À remettre à jour' : 'Remises à jour', 'Déjà faites', 'Vides'], $rows);
        if ($clear) {
            $io->writeln(sprintf('Valeurs lisibles %s : %d.', $dryRun ? 'à vider' : 'vidées', $cleared));
        }
        if ($dryRun && !$readableRules && $todo === 0) {
            $this->tellLeftovers($io, $tables);
        }
        $io->success(sprintf('%s : %d valeur(s) %s. Toutes les valeurs chiffrées ont été relues et vérifiées.', $dryRun ? 'Essai, rien n\'a été enregistré' : 'Fait', $todo, $dryRun ? 'à écrire' : 'écrite(s)'));

        return Command::SUCCESS;
    }

    /**
     * Une valeur effacee reste lisible dans les pages libres du fichier tant qu'il n'est pas reecrit (VACUUM). Chaque
     * texte des Courses est donc cherche dans le fichier, puis dans une copie neuve: s'il s'y trouve plus souvent que
     * dans la copie, c'est un reste. (La comparaison ecarte le meme mot ecrit ailleurs de plein droit, une categorie de
     * la Banque par exemple.)
     *
     * @param array<string, array<string, string>> $tables
     */
    private function tellLeftovers(SymfonyStyle $io, array $tables): void
    {
        $path = (string) ($this->connection->getParams()['path'] ?? '');
        $copy = is_file($path) ? tempnam(sys_get_temp_dir(), 'essai_') : false;
        if ($copy === false) {
            $io->warning('Le fichier de la base n\'a pas pu être contrôlé : introuvable, ou dossier temporaire fermé à l\'écriture.');

            return;
        }
        try {
            $this->connection->executeStatement('VACUUM INTO ' . $this->connection->quote($copy));
            $clean = (string) file_get_contents($copy);
        } finally {
            @unlink($copy);
        }
        $file = (string) file_get_contents($path) . (is_file($path . '-wal') ? (string) file_get_contents($path . '-wal') : '');

        $texts = [];
        foreach ($tables as $table => $columns) {
            // La position etait un nombre, et l'image est trop grande pour tenir dans une page.
            foreach (array_diff_key($columns, ['latitude' => true, 'data' => true]) as $encrypted) {
                foreach ($this->connection->fetchFirstColumn(sprintf('SELECT %1$s FROM %2$s WHERE %1$s IS NOT NULL', $encrypted, $table)) as $value) {
                    $text = (string) $this->opens($value);
                    if (strlen($text) >= 5) {
                        $texts[$text] = true;
                    }
                }
            }
        }
        $left = 0;
        foreach (array_keys($texts) as $text) {
            $text = (string) $text;
            $left += str_contains($file, $text) && substr_count($file, $text) > substr_count($clean, $text) ? 1 : 0;
        }
        if ($left > 0) {
            $io->warning(sprintf('%d ancien(s) texte(s) des Courses ou des notifications se lisent encore dans le fichier de la base, dans ses pages libres. Réécrivez-le (dbal:run-sql "VACUUM", puis dbal:run-sql "PRAGMA wal_checkpoint(TRUNCATE)"), puis relancez cet essai.', $left));
        } else {
            $io->writeln(sprintf('Fichier de la base : aucun ancien texte des Courses ni des notifications ne s\'y lit (%d textes différents cherchés).', count($texts)));
        }
    }

    /** @return int nombre de valeurs dechiffrees; une seule qui resiste arrete tout */
    private function proveKey(): int
    {
        $proved = 0;
        foreach (self::PROOFS as $table => $column) {
            foreach ($this->connection->fetchFirstColumn(sprintf("SELECT %1\$s FROM %2\$s WHERE id IN (SELECT MIN(id) FROM %2\$s WHERE %1\$s LIKE 'v1:%%' UNION SELECT MAX(id) FROM %2\$s WHERE %1\$s LIKE 'v1:%%')", $column, $table)) as $value) {
                try {
                    $this->encryption->decrypt((string) $value);
                } catch (\Throwable) {
                    throw new \RuntimeException(sprintf('BANK_ENCRYPTION_KEY n\'ouvre pas une valeur déjà chiffrée (%s.%s) : ce n\'est pas la clé de cette base.', $table, $column));
                }
                ++$proved;
            }
        }

        return $proved;
    }

    /**
     * Cle prouvee sur les autres colonnes chiffrees de la base: une seule valeur, ou qu'elle soit, dit que la base a
     * deja une cle. Les documents de la nounou ont la leur (DOCUMENT_ENCRYPTION_KEY) et ne prouvent rien.
     *
     * @return int 1 quand une valeur s'ouvre, 0 quand la base n'en porte aucune
     */
    private function proveKeyElsewhere(): int
    {
        $columns = $this->connection->fetchAllNumeric("SELECT m.name, c.name FROM sqlite_master m, pragma_table_info(m.name) c WHERE m.type = 'table' AND m.name <> 'nanny_document' AND c.name LIKE 'encrypted\\_%' ESCAPE '\\' ORDER BY m.name, c.cid");
        foreach ($columns as [$table, $column]) {
            $value = $this->connection->fetchOne(sprintf("SELECT %1\$s FROM %2\$s WHERE %1\$s LIKE 'v1:%%' LIMIT 1", $column, $table));
            if ($value === false) {
                continue;
            }
            if ($this->opens($value) === null) {
                throw new \RuntimeException(sprintf('BANK_ENCRYPTION_KEY n\'ouvre pas une valeur déjà chiffrée (%s.%s) : ce n\'est pas la clé de cette base.', $table, $column));
            }

            return 1;
        }

        return 0;
    }

    /**
     * @return array{list<array{string, int, int, int, int, int}>, list<string>} une ligne de bilan par colonne, et les ecarts trouves
     */
    private function convert(string $table, bool $readableRules): array
    {
        $known = $this->columnsOf($table);
        $columns = self::COLUMNS[$table] ?? [];
        $counts = array_fill_keys(array_keys($columns), ['new' => 0, 'stale' => 0, 'done' => 0, 'empty' => 0]);
        $key = self::KEYS[$table] ?? null;
        $keys = ['new' => 0, 'stale' => 0, 'done' => 0, 'empty' => 0];
        $before = $this->connection->fetchAllAssociative('SELECT * FROM ' . $table . ' ORDER BY id');

        $wanted = [];
        foreach ($before as $row) {
            $id = (int) $row['id'];
            $changes = [];
            foreach ($columns as $readable => $encrypted) {
                $clear = isset($known[$readable]) ? self::readable($table, $readable, $row) : null;
                $empty = in_array($clear, self::EMPTY, true);
                $wanted[$id][$readable] = $empty ? '' : (string) $clear;
                if ($row[$encrypted] !== null && (!$readableRules || $this->opens($row[$encrypted]) === $wanted[$id][$readable])) {
                    ++$counts[$readable]['done'];
                } elseif ($empty) {
                    ++$counts[$readable]['empty'];
                    if ($row[$encrypted] !== null) {
                        $changes[$encrypted] = null;
                    }
                } else {
                    ++$counts[$readable][$row[$encrypted] === null ? 'new' : 'stale'];
                    $changes[$encrypted] = $this->encryption->encrypt((string) $clear);
                }
            }
            if ($key !== null) {
                $mark = $this->markOf($table, $changes + $row, $readableRules);
                if ($mark === null) {
                    ++$keys['empty'];
                } elseif ($row[$key] === $mark) {
                    ++$keys['done'];
                } else {
                    ++$keys[$row[$key] === null ? 'new' : 'stale'];
                    $changes[$key] = $mark;
                }
            }
            if ($changes !== []) {
                $this->connection->update($table, $changes, ['id' => $id]);
            }
        }

        // Relecture: ce qui est vraiment dans la base, dechiffre et compare.
        $problems = [];
        $after = $this->connection->fetchAllAssociativeIndexed('SELECT id AS indexed_id, * FROM ' . $table . ' ORDER BY id');
        if (count($after) !== count($before)) {
            $problems[] = sprintf('%s : %d ligne(s) avant, %d après.', $table, count($before), count($after));
        }
        foreach ($after as $id => $row) {
            foreach ($columns as $readable => $encrypted) {
                $opened = $this->opens($row[$encrypted]);
                if ($opened === null || ($readableRules && $opened !== $wanted[$id][$readable]) || ($opened === '' && $wanted[$id][$readable] !== '')) {
                    $problems[] = sprintf('%s n° %d : %s ne redonne pas le texte.', $table, $id, $encrypted);
                }
            }
            if ($key !== null && $row[$key] !== $this->markOf($table, $row, $readableRules)) {
                $problems[] = sprintf('%s n° %d : empreinte fausse.', $table, $id);
            }
            if ($table === 'course_chain' && isset($known['chain_key']) && $row['chain_key'] !== null && CourseChains::fold((string) $row['name']) !== $row['chain_key']) {
                $problems[] = sprintf('%s n° %d : la clé de l\'enseigne ne correspond pas à son nom.', $table, $id);
            }
        }

        $lines = [];
        foreach ($counts + ($key !== null ? [$key => $keys] : []) as $name => $count) {
            $lines[] = [$table . '.' . $name, count($before), $count['new'], $count['stale'], $count['done'], $count['empty']];
        }

        return [$lines, $problems];
    }

    /**
     * Empreinte attendue d'une ligne; null quand son texte est vide.
     *
     * @param array<string, mixed> $row
     */
    private function markOf(string $table, array $row, bool $readableRules): ?string
    {
        $user = (int) $row['user_id'];
        if ($table === 'course_line_hint') {
            // Le libelle d'origine n'est pas garde: une fois les colonnes lisibles vides, l'empreinte ne se recalcule
            // plus.
            return ($row['label_hash'] ?? null) !== null && ($readableRules || $row['hint_key'] === null) ? $this->textKey->ofHint($user, (string) ($row['chain_key'] ?? ''), (string) $row['label_hash']) : $row['hint_key'];
        }
        if (self::KEYS[$table] === 'barcode_key') {
            return $this->textKey->ofBarcode($user, $this->opens($row['encrypted_barcode']));
        }
        $text = (string) $this->opens($row[$table === 'course_chain' ? 'encrypted_name' : 'encrypted_label']);
        if ($text === '') {
            return null;
        }

        return match ($table) {
            'course_chain' => $this->textKey->of($user, CourseTextKey::CHAIN, CourseChains::fold($text)),
            'course_store_alias' => $this->textKey->of($user, CourseTextKey::STORE_ALIAS, $text),
            default => $this->textKey->of($user, CourseTextKey::PRODUCT_ALIAS, $text),
        };
    }

    /**
     * La valeur a chiffrer, telle que l'application la lira.
     *
     * @param array<string, mixed> $row
     */
    private static function readable(string $table, string $column, array $row): ?string
    {
        if ($table === 'course_store' && $column === 'latitude') {
            return $row['latitude'] !== null && $row['longitude'] !== null ? sprintf('%s,%s', number_format((float) $row['latitude'], 6, '.', ''), number_format((float) $row['longitude'], 6, '.', '')) : null;
        }
        if ($table === 'course_picture' && $column === 'data' && $row['data'] !== null) {
            $binary = base64_decode((string) $row['data'], true);

            return $binary !== false ? $binary : throw new \RuntimeException(sprintf('course_picture n° %d : image illisible.', $row['id']));
        }

        return $row[$column] === null ? null : (string) $row[$column];
    }

    /** Texte d'une valeur chiffree ('' pour une valeur absente); null si elle ne s'ouvre pas. */
    private function opens(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (!str_starts_with((string) $value, 'v1:')) {
            return null;
        }
        try {
            return $this->encryption->decrypt((string) $value);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string, array<string, string>> $tables */
    private function clearReadable(array $tables): int
    {
        $cleared = 0;
        foreach (array_keys($tables + self::ALSO_READABLE) as $table) {
            foreach ([...array_keys(self::COLUMNS[$table] ?? []), ...(self::ALSO_READABLE[$table] ?? [])] as $column) {
                $definition = $this->columnsOf($table)[$column] ?? null;
                if ($definition === null) {
                    continue;
                }
                // Une colonne obligatoire reprend sa valeur par defaut, vide elle aussi ('' ou une liste vide).
                $value = (bool) $definition['notnull'] ? (string) $definition['dflt_value'] : 'NULL';
                $cleared += (int) $this->connection->executeStatement(sprintf("UPDATE %1\$s SET %2\$s = %3\$s WHERE %2\$s IS NOT NULL AND %2\$s NOT IN ('', '[]', '{}')", $table, $column, $value));
            }
        }

        return $cleared;
    }

    /** @return array<string, array<string, mixed>> */
    private function columnsOf(string $table): array
    {
        return $this->columns[$table] ??= array_column($this->connection->fetchAllAssociative('PRAGMA table_info(' . $table . ')'), null, 'name');
    }
}
