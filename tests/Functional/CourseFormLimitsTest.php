<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankTransaction;
use App\Entity\CourseChain;
use App\Entity\CourseStore;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Un nom trop long ou un fichier absent: le formulaire le dit, et aucune page ne s'arrete. */
final class CourseFormLimitsTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private User $user;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $this->user = (new User())->setUsername('limites')->setEmail('limites@example.test')->setPassword('test-password')->setEmailVerified(true);
        $this->entityManager->persist($this->user);
        $this->entityManager->flush();
        $this->client->loginUser($this->user);
    }

    /** Deux enseignes dont les 120 premiers caracteres sont les memes ont une seule fiche, et la page s'ouvre toujours. */
    public function testAVeryLongChainNameNeverStopsTheStoresPage(): void
    {
        foreach (['A', 'B'] as $end) {
            $this->entityManager->persist((new CourseStore())->setUser($this->user)->setEncryptedName('Magasin ' . $end)->setChain('Enseigne' . str_repeat('x', 125) . $end)->setCountry('FR'));
        }
        $this->entityManager->flush();
        for ($visit = 0; $visit < 3; ++$visit) {
            $this->client->request('GET', '/courses/stores');
            self::assertResponseIsSuccessful('Visite ' . $visit);
        }
        self::assertCount(1, static::getContainer()->get(EntityManagerInterface::class)->getRepository(CourseChain::class)->findAll());
    }

    public function testATooLongStoreOrChainNameIsRefused(): void
    {
        $form = $this->client->request('GET', '/courses/stores/new')->filter('form[name="course_store"]')->form();
        $form['course_store[name]'] = str_repeat('m', 121);
        $form['course_store[chain]'] = str_repeat('e', 121);
        $this->client->submit($form);
        $text = $this->client->getCrawler()->filter('main')->text();
        self::assertStringContainsString('Le nom du magasin est trop long : 120 caractères au plus.', $text);
        self::assertStringContainsString('Le nom de l\'enseigne est trop long : 120 caractères au plus.', $text);
        self::assertSame(0, static::getContainer()->get(EntityManagerInterface::class)->getRepository(CourseStore::class)->count([]));
        $form['course_store[name]'] = str_repeat('m', 120);
        $form['course_store[chain]'] = str_repeat('e', 120);
        $this->client->submit($form);
        self::assertResponseRedirects('/courses/stores');
    }

    public function testAnUploadWithoutAFileIsSaid(): void
    {
        $form = $this->client->request('GET', '/courses/upload')->filter('form[enctype="multipart/form-data"]')->form();
        $this->client->submit($form);
        self::assertLessThan(500, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Aucun fichier n\'a été reçu.', $this->client->getCrawler()->filter('main')->text());

        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $user = $manager->getRepository(User::class)->find($this->user->getId());
        $account = (new BankAccount())->setUser($user)->setEncryptedName('Compte')->setType(BankAccount::TYPE_CURRENT);
        $operation = (new BankTransaction())->setUser($user)->setAccount($account)->setDate(new \DateTimeImmutable('2026-11-02'))->setEncryptedLabel('Achat')->setSignedAmount(12.5, BankTransaction::TYPE_EXPENSE)->setStatus(BankTransaction::STATUS_REAL);
        $manager->persist($account);
        $manager->persist($operation);
        $manager->flush();
        $form = $this->client->request('GET', '/bank/transactions/' . $operation->getPublicId() . '/edit')->filter('form[name="bank_attachment"]')->form();
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertStringContainsString('fichier manquant ou invalide', $this->client->followRedirect()->filter('body')->html());
    }
}
