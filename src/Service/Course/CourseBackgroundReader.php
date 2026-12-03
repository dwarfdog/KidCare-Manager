<?php

namespace App\Service\Course;

use App\Entity\CourseReceipt;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Lance la lecture d'un ticket a part de la page (commande app:courses:read), pour que l'envoi d'une
 * photo ne fasse pas attendre. Si le lancement n'est pas possible sur la machine (PHP en ligne de
 * commande introuvable, lancement de programmes interdit), la commande reste disponible pour une
 * tache planifiee, et l'ecran des tickets propose "Lire maintenant".
 */
final class CourseBackgroundReader
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
        #[Autowire('%kernel.environment%')] private readonly string $environment,
    ) {
    }

    /** Vrai quand cette machine sait lancer une commande a part (jamais en test: les tests font le travail eux-memes). */
    public function canLaunch(): bool
    {
        return $this->environment !== 'test' && (new PhpExecutableFinder())->find(false) !== false;
    }

    /** @return bool faux quand la lecture n'a pas pu etre lancee */
    public function launch(CourseReceipt $receipt): bool
    {
        // En test, rien n'est lance a part: les tests lisent le ticket eux-memes.
        if ($this->environment === 'test') {
            return false;
        }
        $php = (new PhpExecutableFinder())->find(false);
        if ($php === false) {
            return false;
        }
        return $this->start($php, ['app:courses:read', $receipt->getPublicId()]);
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
        // web, PATH et le dossier temporaire en sont absents. On transmet donc tout l'environnement.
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

            // Linux: nohup et "&" detachent la commande du processus web.
            $command = 'nohup ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' > /dev/null 2>&1 &';
            $process = Process::fromShellCommandline($command, $this->projectDir, $env);
            $process->setTimeout(10);
            $process->run();

            return $process->isSuccessful();
        } catch (\Throwable) {
            return false;
        }
    }
}
