<?php

namespace App\Service\Course;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Lance a part de la page une commande de la partie Courses (l'ouvrier de la file de lecture des tickets,
 * la recherche des produits par Claude), pour que l'ecran ne fasse pas attendre. Si le lancement n'est
 * pas possible sur la machine (PHP en ligne de commande introuvable, lancement de programmes interdit),
 * les commandes restent disponibles pour une tache planifiee, et l'ecran des tickets propose
 * « Lire maintenant ». La lecture d'un ticket lancee seule (app:courses:read) passe par la file.
 *
 * Sous Linux, ce que la commande lancee ecrit (et son erreur si elle s'arrete aussitot: mauvaise version de PHP,
 * droits, extension manquante) va dans var/log/courses-work.log.
 */
final class CourseBackgroundReader
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
        #[Autowire('%kernel.environment%')] private readonly string $environment,
        #[Autowire('%kernel.logs_dir%')] private readonly string $logsDir,
    ) {
    }

    /**
     * Ligne de shell (Linux) qui detache la commande du processus web, sa sortie ajoutee au journal.
     *
     * @param list<string> $arguments
     */
    public static function detachedCommand(array $arguments, string $logFile): string
    {
        return 'nohup ' . implode(' ', array_map(self::quote(...), $arguments)) . ' >> ' . self::quote($logFile) . ' 2>&1 &';
    }

    /** Argument entre apostrophes pour un shell POSIX (ce que fait escapeshellarg sous Linux). */
    private static function quote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }

    /**
     * Vrai quand cette machine sait lancer une commande a part (jamais en test: les tests font le travail eux-memes).
     */
    public function canLaunch(): bool
    {
        return $this->environment !== 'test' && (new PhpExecutableFinder())->find(false) !== false;
    }

    /**
     * Lance a part une autre commande de la partie Courses (recherche des produits par Claude).
     *
     * @param list<string> $arguments nom de la commande, puis ses arguments
     * @return bool faux quand elle n'a pas pu etre lancee
     */
    public function launchCommand(array $arguments): bool
    {
        if ($this->environment === 'test') {
            return false;
        }
        $php = (new PhpExecutableFinder())->find(false);

        return $php !== false && $this->start($php, $arguments);
    }

    /** @param list<string> $command */
    private function start(string $php, array $command): bool
    {
        $console = $this->projectDir . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'console';
        $arguments = [$php, $console, ...$command, '--env=' . $this->environment, '--no-interaction'];

        // Le processus detache doit trouver Tesseract et Ghostscript (PATH) et un dossier temporaire.
        // Symfony ne transmet a un processus que les variables presentes dans $_SERVER: sous un serveur
        // web, PATH et le dossier temporaire en sont absents. Tout l'environnement est donc transmis.
        $temp = sys_get_temp_dir();
        $env = array_filter(getenv(), 'is_string') + ['TEMP' => $temp, 'TMP' => $temp, 'TMPDIR' => $temp];

        try {
            if (DIRECTORY_SEPARATOR === '\\') {
                // Windows: un processus dans sa propre console survit a la fin de la requete.
                $process = new Process($arguments, $this->projectDir, $env);
                $process->setOptions(['create_new_console' => true]);
                $process->disableOutput();
                $process->start();

                return true;
            }

            // Linux: nohup et "&" detachent la commande du processus web; sa sortie va dans le journal.
            if (!is_dir($this->logsDir)) {
                @mkdir($this->logsDir, 0775, true);
            }
            $command = self::detachedCommand($arguments, $this->logsDir . '/courses-work.log');
            $process = Process::fromShellCommandline($command, $this->projectDir, $env);
            $process->setTimeout(10);
            $process->run();

            return $process->isSuccessful();
        } catch (\Throwable) {
            return false;
        }
    }
}
