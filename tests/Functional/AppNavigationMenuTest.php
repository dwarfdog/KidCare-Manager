<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankRecurringRule;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Menu: selecteur des espaces en haut, rubriques de l'espace ouvert rangees par usage, compteurs
 * « a faire », raccourcis sur l'Accueil et les pages hors espace (ordinateur et « Menu » du telephone).
 */
final class AppNavigationMenuTest extends WebTestCase
{
    private const SHORTCUTS = ['Planning', 'Paiements', 'Nounous', 'Modèles', 'Tableau de bord', 'Opérations', 'Comptes', 'Mes courses', 'Catalogue', 'Comparer', 'Tickets', 'Magasins'];

    private KernelBrowser $client;
    private User $user;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $encryption = static::getContainer()->get(BankEncryptionService::class);
        $this->user = (new User())->setUsername('menu')->setEmail('menu@example.test')->setPassword('hash')->setEmailVerified(true);
        $account = (new BankAccount())->setUser($this->user)->setEncryptedName((string) $encryption->encrypt('Courant'))->setType(BankAccount::TYPE_CURRENT)->setInitialBalance(500)
            ->setInitialBalanceDate(new \DateTime('2025-01-01'));
        // Recurrence inactive: rien n'est genere pendant le test, seule l'operation ci-dessous compte.
        $rule = (new BankRecurringRule())->setUser($this->user)->setAccount($account)->setEncryptedLabel((string) $encryption->encrypt('Internet'))
            ->setSignedAmount(-30)->setFrequency(BankRecurringRule::FREQUENCY_MONTHLY)->setStartDate(new \DateTime('2025-01-10'))->setActive(false);
        $generated = (new BankTransaction())->setUser($this->user)->setAccount($account)->setDate(new \DateTime('-3 days'))
            ->setEncryptedLabel((string) $encryption->encrypt('Internet'))->setSignedAmount(-30)->setStatus(BankTransaction::STATUS_REAL)->setRecurringRule($rule);
        foreach ([$this->user, $account, $rule, $generated] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();
        $this->client->loginUser($this->user);
    }

    public function testHomeAndPagesOutsideASpaceShowTheShortcutsWithTheirCounters(): void
    {
        foreach (['/', '/archives'] as $page) {
            $crawler = $this->client->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            $sidebar = $this->sidebar($crawler);
            self::assertSame(['Accueil', 'Nounou', 'Banque', 'Courses'], $this->texts($sidebar->filter('a.app-nav-space')), $page);
            self::assertSame(['Nounou', 'Banque', 'Courses'], $this->texts($sidebar->filter('p[id^="nav-shortcuts-"]')), $page);
            self::assertSame(self::SHORTCUTS, $this->texts($sidebar->filter('.app-nav-label')), $page);

            // Compteur: le nombre visible, le texte complet pour les lecteurs d'ecran; aucun compteur a zero.
            self::assertSame(['1'], $this->texts($sidebar->filter('.app-nav-badge')), $page);
            $operations = $sidebar->filter('a.app-nav-item')->reduce(static fn (Crawler $link): bool => str_contains($link->text(), 'Opérations'));
            self::assertSame('1', trim($operations->filter('.app-nav-badge')->text()));
            self::assertStringContainsString('1 opération à vérifier : une récurrence ou une échéance de prêt passée en réelle toute seule', $operations->text());

            // « Menu » du telephone: les memes raccourcis, ranges par espace.
            $sheet = $crawler->filter('#app-menu-sheet');
            self::assertSame(['Nounou', 'Banque', 'Courses'], $this->texts($sheet->filter('h3')), $page);
            self::assertCount(1, $sheet->filter('.app-nav-badge'));
        }
    }

    public function testTheBankIsGroupedByUse(): void
    {
        $crawler = $this->client->request('GET', '/bank/recurring');
        self::assertResponseIsSuccessful();
        $sidebar = $this->sidebar($crawler);
        self::assertSame('Banque', trim($sidebar->filter('a.app-nav-space.is-active')->text()));
        self::assertSame(['Tableau de bord', 'Opérations', 'Comptes'], $this->texts($sidebar->filter('ul.space-y-0\\.5')->first()->filter('.app-nav-label')));
        self::assertSame(['Saisir et ranger', 'Prévoir', 'Prêts', 'Analyser', 'Épargne et patrimoine', 'Réglages'], $this->texts($sidebar->filter('details.app-nav-group > summary')));
        self::assertSame('Récurrences', trim($sidebar->filter('a.app-nav-item.is-active .app-nav-label')->text()));
        self::assertCount(23, $sidebar->filter('.app-nav-label'), 'Les 23 rubriques de la Banque sont toutes présentes.');

        // Telephone: les pastilles montrent le premier groupe (3 rubriques) puis « Tout ».
        self::assertSame(['Tableau de bord', 'Opérations', 'Comptes', 'Récurrences', 'Tout'], $this->texts($crawler->filter('nav.app-chips a, nav.app-chips button')));
    }

    public function testCoursesAndNannyLabels(): void
    {
        $crawler = $this->client->request('GET', '/courses/settings');
        self::assertResponseIsSuccessful();
        self::assertSame(['Suivi', 'Réglages'], $this->texts($this->sidebar($crawler)->filter('details.app-nav-group > summary')));

        $crawler = $this->client->request('GET', '/care-template');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Modèles');
        self::assertSame('Modèles', trim($this->sidebar($crawler)->filter('a.app-nav-item.is-active .app-nav-label')->text()));
    }

    private function sidebar(Crawler $crawler): Crawler
    {
        return $crawler->filter('nav[aria-label="Navigation principale"]');
    }

    /** @return list<string> */
    private function texts(Crawler $nodes): array
    {
        return array_values($nodes->each(static fn (Crawler $node): string => trim(preg_replace('/\s+/', ' ', $node->text()) ?? '')));
    }
}
