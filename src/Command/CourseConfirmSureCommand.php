<?php

namespace App\Command;

use App\Entity\CourseReceipt;
use App\Repository\CourseReceiptRepository;
use App\Service\Course\CourseQueue;
use App\Service\Course\CourseReceiptAutoConfirmer;
use App\Service\Course\CourseReceiptReviewService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Retente la confirmation sans relecture des tickets a relire (meme chose que le bouton « Revérifier
 * les tickets à relire »): apres un import d'operations dans la Banque, l'archivage d'un doublon, ou
 * l'arrivee du second ticket d'une operation partagee. Avec --archive, archive d'abord les tickets
 * donnes par leur identifiant public (un doublon), comme le ferait le bouton de la liste.
 */
#[AsCommand(name: 'app:courses:confirm-sure', description: 'Retente la confirmation sans relecture des tickets de courses à relire.')]
final class CourseConfirmSureCommand extends Command
{
    public function __construct(
        private readonly CourseReceiptRepository $receipts,
        private readonly CourseReceiptAutoConfirmer $autoConfirmer,
        private readonly CourseReceiptReviewService $reviewService,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseQueue $queue,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('archive', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Identifiant public d\'un ticket à archiver avant la vérification (option répétable).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        foreach ((array) $input->getOption('archive') as $publicId) {
            $receipt = $this->receipts->findOneBy(['publicId' => (string) $publicId]);
            if ($receipt === null || $receipt->getUser() === null || $receipt->isArchived()) {
                $io->error('Ticket introuvable ou déjà archivé : ' . $publicId);

                return Command::FAILURE;
            }
            $lock = $this->queue->receiptLock($receipt->getPublicId());
            $writes = $this->queue->receiptsWriteLock($receipt->getUser());
            try {
                if (!CourseQueue::waitFor($lock, 10.0) || !CourseQueue::waitFor($writes, 10.0)) {
                    $io->error('Ticket en cours de lecture ou d\'enregistrement ailleurs, non archivé : ' . $publicId);

                    return Command::FAILURE;
                }
                $this->entityManager->refresh($receipt);
                if ($receipt->isArchived()) {
                    $io->error('Ticket introuvable ou déjà archivé : ' . $publicId);

                    return Command::FAILURE;
                }
                $this->reviewService->archive($receipt->getUser(), $receipt);
                $this->entityManager->flush();
            } catch (\DomainException $exception) {
                $io->error($exception->getMessage());

                return Command::FAILURE;
            } finally {
                $writes->release();
                $lock->release();
            }
            $io->writeln(sprintf('Archivé : ticket du %s, %s €.', $receipt->getPurchaseDate()?->format('d/m/Y') ?? '?', number_format($receipt->getTotalAmount(), 2, ',', ' ')));
            foreach ($this->reviewService->notices() as $notice) {
                $io->writeln('  ' . $notice);
            }
        }

        $confirmed = 0;
        $pending = 0;
        $left = [];
        $before = $this->receipts->findBy(['status' => CourseReceipt::STATUS_PENDING_REVIEW, 'archivedAt' => null], ['id' => 'ASC']);
        foreach ($before as $receipt) {
            // Un ticket deja confirme en cours de route (second ticket d'une operation partagee) est compte une fois.
            if ($receipt->getUser() === null || !$receipt->isPendingReview()) {
                continue;
            }
            $outcome = $this->autoConfirmer->recheck($receipt->getUser(), $receipt);
            if ($outcome === null) {
                $io->writeln(sprintf('Ticket %s : confirmé, archivé ou en cours de lecture entre-temps, laissé.', $receipt->getPublicId()));
                $left[$receipt->getPublicId()] = true;
                continue;
            }
            $io->writeln(sprintf('%s %8s € : %s', $receipt->getPurchaseDate()?->format('d/m/Y') ?? 'sans date ', number_format($receipt->getTotalAmount(), 2, ',', ' '), ($outcome['confirmed'] ? 'CONFIRME, ' : 'à relire, ') . $outcome['reason']));
        }
        // Compte exact: les tickets qui etaient a relire au depart et qui sont confirmes a l'arrivee.
        foreach ($before as $receipt) {
            $confirmed += $receipt->isConfirmed() && !isset($left[$receipt->getPublicId()]) ? 1 : 0;
            $pending += $receipt->isPendingReview() && !$receipt->isArchived() ? 1 : 0;
        }
        $io->success(sprintf('%d ticket(s) confirmé(s) sans relecture pendant cette vérification ; %d restent à relire.', $confirmed, $pending));

        return Command::SUCCESS;
    }
}
