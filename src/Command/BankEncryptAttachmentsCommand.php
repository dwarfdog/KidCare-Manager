<?php

namespace App\Command;

use App\Entity\BankAttachment;
use App\Service\BankAttachmentManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Reprise ponctuelle: les pieces jointes de la Banque enregistrees sans chiffrement sont
 * en clair dans la base. Cette commande les chiffre avec DOCUMENT_ENCRYPTION_KEY, comme les autres; une piece deja
 * chiffree est laissee telle quelle, la commande peut donc etre relancee sans risque. Pieces archivees comprises.
 * Elle n'affiche que des nombres. A lancer apres une sauvegarde (app:backup:database), d'abord avec --dry-run.
 */
#[AsCommand(name: 'app:bank:encrypt-attachments', description: 'Chiffre les pièces jointes de la Banque encore enregistrées en clair.')]
final class BankEncryptAttachmentsCommand extends Command
{
    private const BATCH = 20;

    public function __construct(
        private readonly BankAttachmentManager $attachments,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Compter sans rien enregistrer');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');
        $ids = array_map('intval', $this->entityManager->createQueryBuilder()
            ->select('a.id')->from(BankAttachment::class, 'a')->orderBy('a.id', 'ASC')
            ->getQuery()->getSingleColumnResult());

        $plain = 0;
        foreach (array_chunk($ids, self::BATCH) as $chunk) {
            foreach ($this->entityManager->getRepository(BankAttachment::class)->findBy(['id' => $chunk]) as $attachment) {
                if ($this->attachments->isEncrypted($attachment)) {
                    continue;
                }
                ++$plain;
                if (!$dryRun) {
                    $this->attachments->encryptExisting($attachment);
                }
            }
            if (!$dryRun) {
                $this->entityManager->flush();
            }
            $this->entityManager->clear();
        }

        $output->writeln(sprintf(
            '%s : %d pièce(s) jointe(s) %s sur %d ; %d déjà chiffrée(s).',
            $dryRun ? 'Essai' : 'Fait',
            $plain,
            $dryRun ? 'à chiffrer' : 'chiffrée(s)',
            count($ids),
            count($ids) - $plain,
        ));

        return Command::SUCCESS;
    }
}
