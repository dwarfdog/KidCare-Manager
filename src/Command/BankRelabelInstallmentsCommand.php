<?php

namespace App\Command;

use App\Entity\BankAccount;
use App\Repository\BankAccountRepository;
use App\Repository\BankTransactionRepository;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Accentue les echeances de pret ecrites
 * « Echeance pret ... », sans accents. Le generateur ecrit « Échéance prêt ... » et remet a jour les
 * echeances prevues, mais pas celles deja passees. Cette commande remplace le debut du libelle sur les operations
 * rattachees a un pret, sauf celles retouchees a la main. Le reste du libelle (nom du pret) est garde tel quel.
 * Elle n'affiche que des nombres, jamais un libelle. A lancer apres une sauvegarde (app:backup:database).
 */
#[AsCommand(name: 'app:bank:relabel-installments', description: 'Accentue le libellé des échéances de prêt écrites sans accents (« Echeance pret » devient « Échéance prêt »).')]
final class BankRelabelInstallmentsCommand extends Command
{
    private const OLD = 'Echeance pret';
    private const NEW = 'Échéance prêt';

    public function __construct(
        private readonly BankAccountRepository $accountRepository,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankEncryptionService $encryption,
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
        $seen = 0;
        $renamed = 0;
        $keptManual = 0;
        foreach ($this->accountRepository->findBy(['type' => BankAccount::TYPE_LOAN]) as $loan) {
            foreach ($this->transactionRepository->findEverythingForLoan($loan) as $transaction) {
                ++$seen;
                $label = $this->encryption->decrypt($transaction->getEncryptedLabel());
                if ($label !== self::OLD && !str_starts_with($label, self::OLD . ' ')) {
                    continue;
                }
                if ($transaction->isManuallyEdited()) {
                    ++$keptManual;
                    continue;
                }
                ++$renamed;
                if (!$dryRun) {
                    $transaction->setEncryptedLabel($this->encryption->encrypt(self::NEW . substr($label, strlen(self::OLD))) ?? '');
                }
            }
        }
        if (!$dryRun) {
            $this->entityManager->flush();
        }

        $output->writeln(sprintf(
            '%s : %d échéance(s) %s sur %d opération(s) de prêt ; %d retouchée(s) à la main laissée(s) telle(s) quelle(s).',
            $dryRun ? 'Essai' : 'Fait',
            $renamed,
            $dryRun ? 'à renommer' : 'renommée(s)',
            $seen,
            $keptManual,
        ));

        return Command::SUCCESS;
    }
}
