<?php

namespace App\Command;

use App\Entity\CourseReceipt;
use App\Repository\CourseReceiptRepository;
use App\Service\Course\Ai\CourseProductResearchLauncher;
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
        $users = [];
        foreach ($pending as $receipt) {
            if ($receipt->getStatus() !== CourseReceipt::STATUS_PROCESSING) {
                continue;
            }
            $this->importService->readPending($receipt);
            $this->entityManager->flush();
            ++$read;
            if ($receipt->getUser() !== null) {
                $users[(int) $receipt->getUser()->getId()] = $receipt->getUser();
            }
            $io->writeln(sprintf('Ticket %s : %s, %d ligne(s).', $receipt->getPublicId(), $receipt->getStatus() === CourseReceipt::STATUS_FAILED ? 'lecture échouée' : 'lu', $receipt->getLines()->count()));
        }
        // Les produits crees par un ticket confirme sans relecture sont recherches a leur tour, si c'est active.
        foreach ($users as $user) {
            $this->researchLauncher->launchIfDue($user);
        }
        $io->success(sprintf('%d ticket(s) lu(s).', $read));

        return Command::SUCCESS;
    }
}
