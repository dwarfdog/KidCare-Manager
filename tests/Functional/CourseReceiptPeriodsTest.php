<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankRecurringRule;
use App\Entity\CourseReceipt;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseStatisticsService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Historique des tickets par periode de paie: memes periodes et meme somme que l'ecran Depenses, tickets confirmes
 * seulement, et un total qui vaut pour toute la periode meme quand elle est a cheval sur deux pages.
 *
 * Tout est invente.
 */
final class CourseReceiptPeriodsTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private BankEncryptionService $encryption;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Un seul noyau pour tout le test: les services appeles directement et les pages partagent la meme base
        // ouverte.
        $this->client->disableReboot();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->encryption = static::getContainer()->get(BankEncryptionService::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testReceiptsAreGroupedByTheSamePeriodsAsTheExpensesScreen(): void
    {
        [$user, $account] = $this->fixture('periodes');
        $store = $this->store($user, 'Lidl Exempleville', 'Lidl', 'FR');
        $this->entityManager->persist((new BankRecurringRule())->setUser($user)->setAccount($account)->setEncryptedLabel($this->encryption->encrypt('Salaire') ?? '')->setSignedAmount(2000)->setSalaryReference(true)->setFrequency(BankRecurringRule::FREQUENCY_MONTHLY)->setStartDate(new \DateTime('2026-01-28')));
        // 120 tickets de 1 € dans la periode du 28/03 au 27/04, 1 la veille: la periode continue sur la page 2.
        foreach ([...array_fill(0, 119, '2026-04-10'), '2026-03-28', '2026-03-27'] as $date) {
            $this->entityManager->persist($this->ticket($user, $store, $date)->markConfirmed());
        }
        // A relire: ni compte, ni additionne.
        $this->entityManager->persist($this->ticket($user, $store, '2026-04-11')->setStatus(CourseReceipt::STATUS_PENDING_REVIEW));
        $this->entityManager->flush();
        $this->client->loginUser($user);

        $heads = fn (string $url): array => $this->client->request('GET', $url)->filter('tr[data-receipt-periods-target="head"]')->each(static fn ($node): string => trim((string) preg_replace('/[ \t\r\n]+/', ' ', $node->text())));
        $april = 'Paie du 28/03 au 27/04/2026 · 120 tickets confirmés · total payé 120,00 €';
        self::assertSame([$april], $heads('/courses/receipts'));
        self::assertResponseIsSuccessful();
        self::assertSame([$april, 'Paie du 28/02 au 27/03/2026 · 1 ticket confirmé · total payé 1,00 €'], $heads('/courses/receipts?page=2'));
        self::assertSame(120.0, static::getContainer()->get(CourseStatisticsService::class)->dashboard($user, '2026-04')['periodSpend']);
        self::assertCount(21, $this->client->getCrawler()->filter('tr[data-row-key]'));
        self::assertSame('Confirmé par vous', $this->client->getCrawler()->filter('tr[data-row-key] [role=img]')->attr('aria-label'));
    }

    private function ticket(User $user, CourseStore $store, string $date): CourseReceipt
    {
        return (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime($date))->setTotalAmount(1.0);
    }

    private function fixture(string $username): array
    {
        $user = (new User())->setUsername($username)->setPassword('test-password')->setEmail($username . '@example.test')->setEmailVerified(true);
        $account = (new BankAccount())->setUser($user)->setEncryptedName($this->encryption->encrypt('Compte courant') ?? '')->setType(BankAccount::TYPE_CURRENT);
        $food = (new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE);
        foreach ([$user, $account, $food] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
        static::getContainer()->get(CourseCategorySeeder::class)->ensureForUser($user);
        // Le compte a un palier de budget Claude paye: sans lui, aucune demande a Claude ne part.
        static::getContainer()->get(\App\Repository\CourseSettingsRepository::class)->forUser($user)->setAiPlanChosen(15)->setAiPlanPaid(15);
        $this->entityManager->flush();

        return [$user, $account];
    }

    /** Magasin invente. */
    private function store(User $user, string $name, string $chain, string $country): CourseStore
    {
        $store = (new CourseStore())->setUser($user)->setEncryptedName($this->encryption->encrypt($name) ?? '')->setChain($chain)->setCountry($country);
        $this->entityManager->persist($store);

        return $store;
    }
}
