<?php

namespace App\Tests\Unit;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\MonthlyPayment;
use App\Entity\MonthlyPaymentInstallment;
use App\Entity\User;
use App\Repository\BankCategoryRepository;
use App\Repository\BankTransactionRepository;
use App\Repository\BankTransactionSplitRepository;
use App\Service\BankAuditLogger;
use App\Service\BankEncryptionService;
use App\Service\BankReferenceCategories;
use App\Service\KidCareBankBridge;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class KidCareBankBridgeTest extends TestCase
{
    public function testItCreatesOneNegativeBankExpenseForAnInstallment(): void
    {
        $user = (new User())->setUsername('parent')->setPassword('hash');
        $payment = (new MonthlyPayment())
            ->setUser($user)
            ->setNannyDisplayName('Marie Durand')
            ->setMonth('2026-06')
            ->setTotalAmount(250.75);
        $account = (new BankAccount())->setUser($user)->setEncryptedName('encrypted');
        $category = (new BankCategory())->setUser($user)->setName('Nounou');

        $transactionRepository = $this->createMock(BankTransactionRepository::class);
        $transactionRepository
            ->method('findOneForMonthlyPayment')
            ->with($user, $payment)
            ->willReturn(null);

        $categoryRepository = $this->createMock(BankCategoryRepository::class);
        $categoryRepository
            ->method('findActiveNamed')
            ->willReturn([$category]);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::atLeastOnce())->method('persist');

        $bridge = new KidCareBankBridge(
            new BankEncryptionService(base64_encode(str_repeat('b', 32))),
            new BankReferenceCategories($categoryRepository),
            $transactionRepository,
            $entityManager,
            new BankAuditLogger($entityManager, new NullLogger()),
            $this->createMock(BankTransactionSplitRepository::class),
        );

        // Un acompte de 100,00 sur un mois de 250,75: l'operation porte le montant verse, pas le du du mois.
        $installment = (new MonthlyPaymentInstallment())->setUser($user)->setPayment($payment)->setAmount(100.0)->setPaidOn(new \DateTime('2026-06-30'));
        $transaction = $bridge->createExpenseForInstallment($user, $installment, $account, null);

        self::assertInstanceOf(BankTransaction::class, $transaction);
        self::assertSame(-100.0, $transaction->getAmount());
        self::assertSame('2026-06-30', $transaction->getDate()->format('Y-m-d'));
        self::assertSame($transaction, $installment->getBankTransaction());
        self::assertSame(BankTransaction::SOURCE_KIDCARE, $transaction->getSource());
        self::assertSame($payment, $transaction->getMonthlyPayment());
    }
}
