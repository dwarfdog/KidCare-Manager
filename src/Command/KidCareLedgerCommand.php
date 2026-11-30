<?php

namespace App\Command;

use App\Entity\MonthlyPaymentAdjustment;
use App\Entity\User;
use App\Repository\MonthlyPaymentAdjustmentRepository;
use App\Repository\MonthlyPaymentRepository;
use App\Repository\NannyRepository;
use App\Service\KidCarePaymentLedger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Remet d'aplomb les comptes des nounous: recalcule chaque mois a partir de ses gardes et porte en
 * reliquat les ecarts des mois soldes. A lancer une fois apres la mise en place des reliquats (les
 * ecarts des anciens mois sont alors classes "ecarts de calcul"); sans danger ensuite.
 */
#[AsCommand(name: 'app:kidcare:ledger', description: 'Recalcule les mois des nounous et reporte les ecarts des mois soldes.')]
final class KidCareLedgerCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MonthlyPaymentRepository $payments,
        private readonly MonthlyPaymentAdjustmentRepository $adjustments,
        private readonly NannyRepository $nannies,
        private readonly KidCarePaymentLedger $ledger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        foreach ($this->entityManager->getRepository(User::class)->findAll() as $user) {
            $byNanny = [];
            foreach ($this->payments->findFiltered($user) as $payment) {
                if ($payment->getNannySnapshotKey() !== null) {
                    $byNanny[$payment->getNannySnapshotKey()][(string) $payment->getMonth()] = $payment->getNannyDisplayName();
                }
            }
            foreach ($byNanny as $key => $months) {
                ksort($months);
                $nanny = $this->nannies->findOneByPublicId($key);
                if ($nanny !== null && !$nanny->isAssignedTo($user)) {
                    $nanny = null;
                }
                foreach (array_keys($months) as $month) {
                    $this->ledger->refreshMonth($user, $nanny, $month, $key, MonthlyPaymentAdjustment::KIND_ROUNDING);
                }
                $due = 0.0;
                $paid = 0.0;
                foreach ($this->payments->findFiltered($user, $key) as $payment) {
                    $due += $payment->getCareAmount();
                    $paid += $payment->getPaidAmount();
                }
                $carried = 0.0;
                $pending = 0.0;
                $lines = $this->adjustments->findForNanny($user, $key);
                foreach ($lines as $line) {
                    $carried += $line->getAmount();
                    if ($line->getTargetPayment() === null) {
                        $pending += $line->getAmount();
                    }
                }
                $io->writeln(sprintf('%s : %d mois, gardes %.2f, versé %.2f, %d reliquat(s) pour %.2f dont %.2f en attente', (string) reset($months), count($months), $due, $paid, count($lines), $carried, $pending));
            }
        }
        $io->success('Comptes des nounous recalculés.');

        return Command::SUCCESS;
    }
}
