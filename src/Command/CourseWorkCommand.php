<?php

namespace App\Command;

use App\EventSubscriber\CourseQueueSubscriber;
use App\Service\Course\CourseQueue;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

/**
 * L'ouvrier a la demande de la file des Courses: traite tout ce qui attend (lecture des tickets,
 * recherches, images a preparer), puis s'arrete. L'application le lance elle-meme apres chaque envoi de
 * ticket; un seul tourne a la fois. Sur un serveur, la meme commande peut etre planifiee chaque minute:
 * elle ne fait rien quand la file est vide.
 */
#[AsCommand(name: 'app:courses:work', description: 'Traite la file des Courses (tickets à lire, recherches), puis s\'arrête quand elle est vide.')]
final class CourseWorkCommand extends Command
{
    public function __construct(
        private readonly CourseQueue $queue,
        private readonly CourseQueueSubscriber $subscriber,
        private readonly LockFactory $lockFactory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('time-limit', null, InputOption::VALUE_REQUIRED, 'Durée maximale en secondes pendant laquelle de nouveaux travaux sont pris.', '3600');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $limit = max(10, (int) $input->getOption('time-limit'));
        $until = time() + $limit;
        $rounds = 0;
        do {
            $lock = $this->lockFactory->createLock(CourseQueue::WORKER_LOCK);
            if (!$lock->acquire()) {
                $io->writeln('Un ouvrier tourne déjà : rien à faire.');

                return Command::SUCCESS;
            }
            try {
                $this->subscriber->stopWhenEmpty = true;
                $consume = $this->getApplication()?->find('messenger:consume');
                if ($consume === null) {
                    $io->error('La commande messenger:consume est introuvable.');

                    return Command::FAILURE;
                }
                $consume->run(new ArrayInput(['receivers' => ['async'], '--time-limit' => (string) max(1, $until - time()), '--memory-limit' => '768M', '--sleep' => '1']), $output);
            } finally {
                $this->subscriber->stopWhenEmpty = false;
                $lock->release();
            }
            // Un travail depose pendant l'arret est repris tout de suite, au lieu d'attendre le prochain reveil.
        } while (++$rounds < 50 && time() < $until && $this->queue->pendingCount() > 0);

        return Command::SUCCESS;
    }
}
