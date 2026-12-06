<?php

namespace App\Command;

use App\Entity\CourseReceipt;
use App\Entity\User;
use App\Repository\CourseReceiptRepository;
use App\Service\Course\Ai\CourseProductResearchLauncher;
use App\Service\Course\CourseQueue;
use App\Service\Course\CourseReceiptImportService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Lit les tickets envoyes en attente de lecture (image ou PDF scanne): lecture optique, lecture des
 * lignes, et relecture par Claude si elle est permise. Lancee par l'application apres chaque envoi;
 * peut aussi tourner en tache planifiee pour rattraper un ticket reste en attente.
 */
#[AsCommand(name: 'app:courses:read', description: 'Lit les tickets de courses en attente de lecture.')]
final class CourseReadCommand extends Command
{
    public function __construct(
        private readonly CourseReceiptRepository $receipts,
        private readonly CourseReceiptImportService $importService,
        private readonly CourseProductResearchLauncher $researchLauncher,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseQueue $queue,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('receipt', InputArgument::OPTIONAL, 'Identifiant public du ticket à lire ; sans lui, tous les tickets en attente sont lus.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $publicId = $input->getArgument('receipt');
        $pending = is_string($publicId) && $publicId !== ''
            ? array_filter([$this->receipts->findOneBy(['publicId' => $publicId])])
            : $this->receipts->findBy(['status' => CourseReceipt::STATUS_PROCESSING, 'archivedAt' => null], ['id' => 'ASC']);

        $read = 0;
        $failed = 0;
        $userIds = [];
        // Chaque ticket est repris par son numero: apres un echec, tout ce qui etait en cours est abandonne
        // (voir plus bas), et les tickets suivants doivent etre relus depuis la base.
        $ids = array_map(static fn (CourseReceipt $receipt): int => (int) $receipt->getId(), array_values($pending));
        foreach ($ids as $id) {
            $receipt = $this->receipts->find($id);
            if (!$receipt instanceof CourseReceipt || $receipt->getStatus() !== CourseReceipt::STATUS_PROCESSING) {
                continue;
            }
            $publicId = $receipt->getPublicId();
            // Le meme verrou que la file: un ticket en cours de lecture ailleurs est laisse.
            $lock = $this->queue->receiptLock($publicId);
            if (!$lock->acquire()) {
                $io->writeln(sprintf('Ticket %s : déjà en cours de lecture, laissé.', $publicId));
                continue;
            }
            try {
                $this->importService->readPending($receipt);
                $this->entityManager->flush();
            } catch (\Throwable $exception) {
                $lock->release();
                // Un ticket qui fait echouer la lecture ne doit pas bloquer les suivants. Rien de ce qui etait
                // en cours pour lui n'est enregistre (ni lignes, ni ecriture a moitie faite): seul son etat
                // d'echec (« Echec de l'analyse ») l'est, pour qu'il sorte de la file et puisse etre saisi a la main.
                ++$failed;
                $io->writeln(sprintf('Ticket %s : erreur inattendue (%s) %s', $publicId, $exception::class, $exception->getMessage()));
                if (!$this->entityManager->isOpen()) {
                    $io->error('L\'enregistrement a échoué : la commande s\'arrête ici.');

                    return Command::FAILURE;
                }
                $this->entityManager->clear();
                $again = $this->receipts->find($id);
                if ($again instanceof CourseReceipt && $again->getStatus() === CourseReceipt::STATUS_PROCESSING) {
                    $again->setStatus(CourseReceipt::STATUS_FAILED)->setProcessingErrors(['La lecture de ce ticket s\'est arrêtée sur une erreur inattendue. Vous pouvez saisir ses lignes à la main, ou renvoyer le fichier.']);
                    $this->entityManager->flush();
                }
                continue;
            }
            $lock->release();
            ++$read;
            if ($receipt->getUser() !== null) {
                $userIds[(int) $receipt->getUser()->getId()] = true;
            }
            $io->writeln(sprintf('Ticket %s : %s, %d ligne(s).', $publicId, $receipt->getStatus() === CourseReceipt::STATUS_FAILED ? 'lecture échouée' : 'lu', $receipt->getLines()->count()));
        }
        // Les produits crees par un ticket confirme sans relecture sont recherches a leur tour, si c'est active.
        foreach (array_keys($userIds) as $userId) {
            $user = $this->entityManager->find(User::class, $userId);
            if ($user instanceof User) {
                $this->researchLauncher->launchIfDue($user);
            }
        }
        $io->success(sprintf('%d ticket(s) lu(s)%s.', $read, $failed > 0 ? sprintf(', %d en erreur', $failed) : ''));

        return Command::SUCCESS;
    }
}
