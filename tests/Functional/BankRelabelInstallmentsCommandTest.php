<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Les echeances « Echeance pret », sans accents, sont accentuees; une echeance retouchee a la main ne bouge pas. */
final class BankRelabelInstallmentsCommandTest extends KernelTestCase
{
    public function testUnaccentedInstallmentLabelsAreAccentedExceptManualOnes(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $encryption = $container->get(BankEncryptionService::class);

        $user = (new User())->setUsername('pret')->setPassword('test-password')->setEmail('pret@example.test')->setEmailVerified(true);
        $current = (new BankAccount())->setUser($user)->setEncryptedName('Courant')->setType(BankAccount::TYPE_CURRENT);
        $loan = (new BankAccount())->setUser($user)->setEncryptedName('Immo')->setType(BankAccount::TYPE_LOAN);
        $entityManager->persist($user);
        $entityManager->persist($current);
        $entityManager->persist($loan);
        $make = function (string $label, bool $manual = false) use ($user, $current, $loan, $encryption, $entityManager): BankTransaction {
            $transaction = (new BankTransaction())->setUser($user)->setAccount($current)->setLoanAccount($loan)
                ->setDate(new \DateTimeImmutable('2026-10-05'))->setEncryptedLabel($encryption->encrypt($label) ?? '')
                ->setSignedAmount(500, BankTransaction::TYPE_EXPENSE)->setStatus(BankTransaction::STATUS_REAL);
            if ($manual) {
                $transaction->markManuallyEdited();
            }
            $entityManager->persist($transaction);

            return $transaction;
        };
        $old = $make('Echeance pret Immo');
        $bare = $make('Echeance pret');
        $manual = $make('Echeance pret Immo', true);
        $other = $make('Echeance pretty');
        $entityManager->flush();

        $tester = new CommandTester((new Application(self::$kernel))->find('app:bank:relabel-installments'));
        $tester->execute(['--dry-run' => true]);
        self::assertStringContainsString('2 échéance(s) à renommer sur 4', $tester->getDisplay());
        $entityManager->clear();
        $label = fn (BankTransaction $transaction): string => $encryption->decrypt($entityManager->find(BankTransaction::class, $transaction->getId())->getEncryptedLabel());
        self::assertSame('Echeance pret Immo', $label($old), 'Un essai n\'enregistre rien.');

        $tester->execute([]);
        self::assertStringContainsString('2 échéance(s) renommée(s)', $tester->getDisplay());
        $entityManager->clear();
        self::assertSame('Échéance prêt Immo', $label($old));
        self::assertSame('Échéance prêt', $label($bare));
        self::assertSame('Echeance pret Immo', $label($manual));
        self::assertSame('Echeance pretty', $label($other));
    }
}
