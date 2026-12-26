<?php

use App\Entity\BankTransaction;
use App\Entity\CourseReceiptPayment;
use App\Entity\User;
use App\Service\Course\CourseQueue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

require dirname(__DIR__) . '/bootstrap.php';

/**
 * Un processus a part, lance par BankOperationsWriteLockTest: prend le verrou des ecritures de tickets d'un compte, le
 * signale, le garde le temps donne, modifie les donnees comme le ferait une correction de ticket, puis le rend.
 *
 * Entree (JSON): user; seconds, duree pendant laquelle le verrou est garde; payment et amount, facultatifs, le paiement
 * de ticket et l'operation qui passent a ce montant; attach, facultatif, l'operation a laquelle ce paiement est rattache.
 *
 *   php tests/Fixtures/hold_account_lock_process.php <fichier cree quand le verrou est pris>
 */
final class AccountLockHolder extends WebTestCase
{
    public static function hold(string $signal): void
    {
        $task = json_decode((string) stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
        self::createClient();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $lock = self::getContainer()->get(CourseQueue::class)->receiptsWriteLock($manager->getRepository(User::class)->findOneBy(['username' => $task['user']]) ?? throw new \RuntimeException('Compte introuvable.'));
        if (!$lock->acquire()) {
            throw new \RuntimeException('Verrou deja pris.');
        }
        touch($signal);
        usleep((int) ($task['seconds'] * 1_000_000));
        if (isset($task['payment'])) {
            $payment = $manager->find(CourseReceiptPayment::class, $task['payment']) ?? throw new \RuntimeException('Paiement introuvable.');
            if (isset($task['attach'])) {
                $payment->setBankTransaction($manager->find(BankTransaction::class, $task['attach']));
            } else {
                $payment->setAmount($task['amount']);
                $payment->getBankTransaction()?->setSignedAmount($task['amount'], BankTransaction::TYPE_EXPENSE);
            }
            $manager->flush();
        }
        $lock->release();
        self::ensureKernelShutdown();
    }
}

AccountLockHolder::hold($argv[1]);
