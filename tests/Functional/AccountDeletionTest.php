<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Entity\UserNotification;
use App\Service\UserAccountManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Supprimer un compte efface toutes ses donnees, Banque et Courses comprises.
 * SQLite tourne sans controle des cles etrangeres.
 */
final class AccountDeletionTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testDeletingAnAccountRemovesItsBankCoursesAndNotificationDataOnly(): void
    {
        $leaving = $this->household('partant');
        $staying = $this->household('voisin');
        $leavingId = (int) $leaving->getId();
        $stayingId = (int) $staying->getId();

        static::getContainer()->get(UserAccountManager::class)->deleteAccount($leaving);
        $this->entityManager->clear();

        foreach (['bank_account', 'bank_category', 'bank_transaction', 'course_store', 'user_notification'] as $table) {
            self::assertSame(0, $this->rows($table, $leavingId), $table . ': il reste des lignes du compte supprime.');
            self::assertSame($table === 'bank_transaction' ? 2 : 1, $this->rows($table, $stayingId), $table . ': les lignes de l\'autre compte ont ete touchees.');
        }
        self::assertNull($this->entityManager->getRepository(User::class)->find($leavingId));
        self::assertNotNull($this->entityManager->getRepository(User::class)->find($stayingId));
    }

    private function household(string $username): User
    {
        $user = (new User())->setUsername($username)->setEmail($username . '@example.test')->setPassword('x');
        $account = (new BankAccount())->setUser($user)->setEncryptedName('Compte ' . $username)->setType(BankAccount::TYPE_CURRENT);
        $category = (new BankCategory())->setUser($user)->setName('Courses')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($user);
        $this->entityManager->persist($account);
        $this->entityManager->persist($category);
        foreach (['2026-11-02', '2026-11-03'] as $date) {
            $this->entityManager->persist((new BankTransaction())
                ->setUser($user)->setAccount($account)->setCategory($category)
                ->setDate(new \DateTimeImmutable($date))->setEncryptedLabel('Achat')
                ->setSignedAmount(12.5, BankTransaction::TYPE_EXPENSE)->setStatus(BankTransaction::STATUS_REAL));
        }
        $this->entityManager->persist((new CourseStore())->setUser($user)->setEncryptedName('Magasin')->setChain('Enseigne')->setCountry('FR'));
        $this->entityManager->persist((new UserNotification())->setUser($user)->setKind('information')->setTitle('Essai')->setMessage('Message')->setDedupeKey('essai-' . $username));
        $this->entityManager->flush();

        return $user;
    }

    private function rows(string $table, int $userId): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE user_id = ?', $table), [$userId]);
    }
}
