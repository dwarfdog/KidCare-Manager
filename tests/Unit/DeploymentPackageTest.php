<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Preparation du paquet du Raspberry Pi (deploy/pc) et migrations sur le Pi (deploy/pi), leurs fonctions seules, dans
 * un dossier invente: jamais de vraie base, de vrai paquet ni de compilation.
 */
final class DeploymentPackageTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = str_replace('\\', '/', sys_get_temp_dir()) . '/paquet_' . bin2hex(random_bytes(4));
        (new Filesystem())->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testATestCacheLeftInThePublicFolderNeverLeavesThePc(): void
    {
        $files = new Filesystem();
        foreach (['bin/console', 'public/index.php', 'public/.htaccess', 'public/build/manifest.json', 'public/bundles/x.js', 'public/var/agents/cache/secret.php'] as $file) {
            $files->dumpFile($this->directory . '/' . $file, 'x');
        }
        [$code, $output] = $this->runFunctions('DOSSIERS=(); FICHIERS=(); MODE=mise-a-jour; PAQUET=paquet; assembler');

        self::assertSame(0, $code, $output);
        self::assertStringContainsString('public/var écarté du paquet', $output);
        foreach (['index.php' => true, '.htaccess' => true, 'build/manifest.json' => true, 'bundles' => false, 'var' => false] as $file => $kept) {
            self::assertSame($kept, file_exists($this->directory . '/paquet/public/' . $file), $file);
        }
    }

    public function testTheInstallationStopsWhenATicketFileIsMissing(): void
    {
        [$code, $output] = $this->runFunctions('console() { echo "appel $1"; [[ $1 != app:courses:ticket-files ]]; }; PAQUET=paquet; preparer_base; echo "suite atteinte"');

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('Contrôle des fichiers des tickets en échec', $output);
        // Arret avant la sauvegarde et avant toute copie.
        self::assertStringNotContainsString('appel app:backup:database', $output);
        self::assertStringNotContainsString('suite atteinte', $output);
    }

    /**
     * Une base du Pi aux textes des Courses encore lisibles: refus, chiffrement, reprise, reecriture.
     *
     * Une autre erreur arrete tout.
     */
    public function testThePiConvertsTheReadableTextsOnlyWhenTheMigrationAsksForIt(): void
    {
        $console = 'colonnes_lisibles() { if [[ -f retirees ]]; then echo 0; else echo 1; fi; }; '
            . 'console() { echo "appel $*" >> appels; if [[ $1 == app:courses:encrypt-texts ]]; then touch chiffre; fi; '
            . 'if [[ $1 == doctrine:migrations:migrate ]]; then if [[ -f chiffre ]]; then touch retirees; else printf "%b\n" "$REFUS"; return 1; fi; fi; }; '
            . 'runuser() { echo "appel $*" >> appels; echo "$OCCUPE|0|0"; }; OCCUPE=0; APP_DIR=/app; ';
        $pi = ['deploy/pi/apres-copie.sh', ['reecrire_base', 'migrer']];

        [$code, $output] = $this->runFunctions('REFUS="lancez d\'abord\n  app:courses:encrypt-texts --clear-readable"; ' . $console . 'migrer', ...$pi);
        self::assertSame(0, $code, $output);
        self::assertSame([
            'appel doctrine:migrations:migrate --allow-no-migration',
            'appel app:courses:encrypt-texts --clear-readable',
            'appel doctrine:migrations:migrate --allow-no-migration',
            'appel doctrine:migrations:up-to-date',
            'appel dbal:run-sql VACUUM',
            'appel -u www-data -- sqlite3 -cmd .timeout 10000 /app/bdd/data.db PRAGMA wal_checkpoint(TRUNCATE);',
        ], file($this->directory . '/appels', FILE_IGNORE_NEW_LINES));
        self::assertStringContainsString('contiennent encore ces textes lisibles', $output);

        // Une base plus ancienne refuse deux fois (Courses, puis notifications); un troisieme refus arrete tout.
        foreach ([2 => 0, 3 => 1] as $refusals => $expected) {
            (new Filesystem())->remove($this->directory . '/appels');
            [$code, $output] = $this->runFunctions('colonnes_lisibles() { echo 0; }; runuser() { echo "0|0|0"; }; APP_DIR=/app; console() { echo "appel $*" >> appels; '
                . 'if [[ $1 == doctrine:migrations:migrate && $(grep -c "appel doctrine:migrations:migrate" appels) -le ' . $refusals . ' ]]; then echo "lancez app:courses:encrypt-texts"; return 1; fi; }; migrer', ...$pi);
            self::assertSame($expected, $code, $output);
            self::assertCount(2, array_keys(file($this->directory . '/appels', FILE_IGNORE_NEW_LINES) ?: [], 'appel app:courses:encrypt-texts --clear-readable', true));
        }

        // Base deja convertie: ni chiffrement ni avis sur les sauvegardes, mais le fichier est reecrit a chaque
        // passage.
        (new Filesystem())->remove($this->directory . '/appels');
        [$code, $output] = $this->runFunctions($console . 'migrer', ...$pi);
        self::assertSame(0, $code, $output);
        self::assertCount(4, file($this->directory . '/appels'));
        self::assertStringNotContainsString('contiennent encore', $output);

        // Un lecteur retient l'ancien contenu: c'est dit, et la mise a jour continue.
        [$code, $output] = $this->runFunctions($console . 'OCCUPE=1; migrer', ...$pi);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('n\'a pas pu être réécrit', $output);

        (new Filesystem())->remove([$this->directory . '/appels', $this->directory . '/chiffre', $this->directory . '/retirees']);
        [$code, $output] = $this->runFunctions('REFUS="disque plein"; ' . $console . 'migrer', ...$pi);
        self::assertSame(1, $code, $output);
        self::assertStringContainsString('Une migration a échoué', $output);
        self::assertCount(1, file($this->directory . '/appels'));
    }

    /** Une mise a jour coupee entre le retrait des colonnes lisibles et la reecriture: la relancer finit le travail. */
    public function testAnInterruptedConversionIsFinishedByTheNextRun(): void
    {
        $file = $this->directory . '/data.db';
        $database = new \PDO('sqlite:' . $file);
        $database->exec('PRAGMA journal_mode = WAL');
        $database->exec('CREATE TABLE course_store (id INTEGER PRIMARY KEY, chain VARCHAR(80), encrypted_chain CLOB)');
        for ($store = 1; $store <= 40; ++$store) {
            $database->exec("INSERT INTO course_store (chain, encrypted_chain) VALUES ('Enseigne Zorblax $store', 'v1:x')");
        }
        // Ce que la commande et la migration ont eu le temps de faire.
        $database->exec('UPDATE course_store SET chain = NULL');
        $database->exec('ALTER TABLE course_store DROP COLUMN chain');
        $database = null;
        $readable = static fn (): int => substr_count((string) file_get_contents($file) . (is_file($file . '-wal') ? (string) file_get_contents($file . '-wal') : ''), 'Enseigne Zorblax');
        self::assertGreaterThan(0, $readable(), 'Le scenario ne laisse aucun ancien texte: il ne prouve rien.');

        file_put_contents($this->directory . '/sql.php', '<?php $base = new PDO("sqlite:data.db"); $row = $base->query($argv[1])->fetch(PDO::FETCH_NUM); echo implode("|", $row ?: []), "\n";');
        $sql = '"' . str_replace('\\', '/', PHP_BINARY) . '" sql.php ';
        [$code, $output] = $this->runFunctions(
            'APP_DIR=/app; colonnes_lisibles() { echo 0; }; console() { if [[ $1 == dbal:run-sql ]]; then ' . $sql . '"$2"; fi; }; runuser() { ' . $sql . '"${@: -1}"; }; migrer',
            'deploy/pi/apres-copie.sh',
            ['reecrire_base', 'migrer'],
        );
        self::assertSame(0, $code, $output);
        self::assertSame(0, $readable(), $output);
        self::assertStringContainsString('Fichier de la base réécrit', $output);
        self::assertSame(40, (int) (new \PDO('sqlite:' . $file))->query('SELECT COUNT(*) FROM course_store')->fetchColumn());
    }

    /**
     * Le journal d'acces du Pi ne garde ni ce qui suit le « ? », ni la page de provenance, ni un code-barres, dans
     * aucun site.
     */
    public function testTheWebServerLogOfThePiKeepsNoQueryString(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/deploy/pi/preparer-pi.sh');
        self::assertSame(1, preg_match("/conf <<'EOF'[^\n]*\n(.*?)\nEOF\n/s", $script, $found));
        $conf = $found[1];

        self::assertSame(1, preg_match('/^log_format maisonnee (.*?);$/ms', $conf, $format));
        self::assertDoesNotMatchRegularExpression('/\$(request|request_uri|args|query_string|http_referer|uri)\b/', $format[1]);
        self::assertStringContainsString('$maisonnee_adresse', $format[1]);
        // Un site sans la ligne reprendrait le format de nginx, adresse complete comprise.
        self::assertSame(preg_match_all('/^server \{$/m', $conf), preg_match_all('/^    access_log \/var\/log\/nginx\/access\.log maisonnee if=\$maisonnee_journal;$/m', $conf));
        self::assertSame(substr_count($conf, 'access_log'), preg_match_all('/^server \{$/m', $conf));

        // Les regles de l'adresse ecrite, appliquees comme nginx: la premiere qui convient.
        self::assertSame(1, preg_match('/^map \$request_uri \$maisonnee_adresse \{\n(.*?)\n\}$/ms', $conf, $map));
        preg_match_all('/^    "~([^"]+)" (\S+);$/m', $map[1], $rules, PREG_SET_ORDER);
        self::assertCount(2, $rules);
        $written = static function (string $uri) use ($rules): string {
            foreach ($rules as [, $pattern, $value]) {
                if (preg_match('#' . $pattern . '#', $uri, $match) === 1) {
                    return $value[0] === '$' ? $match[substr($value, 1)] : $value;
                }
            }

            return '';
        };
        self::assertSame('/courses/stores/nearby', $written('/courses/stores/nearby?place=Zorblax&lat=48.1'));
        self::assertSame('/login', $written('/login'));
        self::assertSame('/courses/barcode/...', $written('/courses/barcode/3017620422003'));
    }

    /**
     * @param list<string> $names
     *
     * @return array{int, string}
     */
    private function runFunctions(string $commands, string $path = 'deploy/pc/preparer-paquet.sh', array $names = ['preparer_base', 'assembler']): array
    {
        // Sous Windows, « bash » seul peut designer celui de WSL: celui de Git, comme pour le vrai script.
        $bash = PHP_OS_FAMILY === 'Windows' ? 'C:\\Program Files\\Git\\bin\\bash.exe' : '/bin/bash';
        if (!is_file($bash)) {
            self::markTestSkipped('bash introuvable.');
        }
        // Tout le script sauf son lancement: les fonctions, sans rien executer.
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path);
        $functions = '';
        foreach (['etape', 'info', 'ok', 'attention', 'erreur'] as $name) {
            self::assertSame(1, preg_match('/^' . $name . '\(\) \{(?:.*\}$|\n.*?^\}$)/m' . ($name === 'erreur' ? 's' : ''), $script, $match), $name);
            $functions .= $match[0] . "\n";
        }
        foreach ($names as $name) {
            self::assertSame(1, preg_match('/^' . $name . '\(\) \{\n.*?^\}$/ms', $script, $match), $name);
            $functions .= $match[0] . "\n";
        }
        file_put_contents($this->directory . '/essai.sh', "set -Eeuo pipefail\nTACHES_SUSPENDUES=0\n" . $functions . $commands . "\n");
        $process = new Process([$bash, 'essai.sh'], $this->directory);
        $process->run();

        return [(int) $process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }
}
