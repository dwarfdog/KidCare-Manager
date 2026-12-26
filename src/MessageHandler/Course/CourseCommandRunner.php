<?php

namespace App\MessageHandler\Course;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Lance, dans le processus de l'ouvrier, une commande de la partie Courses: la recherche des produits et les prix du
 * jour gardent ainsi une seule ecriture, la meme pour un lancement manuel et dans la file.
 */
final class CourseCommandRunner
{
    public function __construct(private readonly KernelInterface $kernel)
    {
    }

    /**
     * @param array<string, mixed> $input nom de la commande sous « command », puis ses options
     *
     * @throws UnrecoverableMessageHandlingException quand la commande echoue: un appel payant n'est jamais rejoue seul
     */
    public function run(array $input): void
    {
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        $output = new BufferedOutput();
        try {
            $code = $application->run(new ArrayInput($input + ['--no-interaction' => true]), $output);
        } catch (\Throwable $exception) {
            throw new UnrecoverableMessageHandlingException(sprintf('%s : %s', (string) $input['command'], $exception->getMessage()), 0, $exception);
        }
        if ($code !== 0) {
            throw new UnrecoverableMessageHandlingException(sprintf('%s a fini en erreur (%d) : %s', (string) $input['command'], $code, mb_substr(trim($output->fetch()), -400)));
        }
    }
}
