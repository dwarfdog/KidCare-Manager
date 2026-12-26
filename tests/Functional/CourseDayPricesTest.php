<?php

namespace App\Tests\Functional;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseShoppingList;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CoursePriceObservationRepository;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseDayPriceFinder;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseCategorySeeder;
use App\Tests\Support\FakeProductAiClient;
use App\Tests\Support\ShopListFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Prix du jour d'une liste: quelles lignes vont a quel magasin, rien ne compte avant la reponse, accepter, refuser, et
 * plus rien le lendemain.
 *
 * Claude est remplace par une reponse connue; tout est invente.
 */
final class CourseDayPricesTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private ShopListFixture $fixture;
    private User $user;

    protected function setUp(): void
    {
        FakeProductAiClient::$responder = null;
        FakeProductAiClient::$asker = null;
        FakeProductAiClient::$asked = [];
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->manager = static::getContainer()->get(EntityManagerInterface::class);
        $schema = new SchemaTool($this->manager);
        $schema->dropSchema($this->manager->getMetadataFactory()->getAllMetadata());
        $schema->createSchema($this->manager->getMetadataFactory()->getAllMetadata());
        $this->user = $this->account('jour');
        $encryption = static::getContainer()->get(BankEncryptionService::class);
        $this->fixture = new ShopListFixture($this->manager, $encryption, static::getContainer()->get(CourseCategorySeeder::class), $this->user);
        // Un autre Lidl jamais visite (meme enseigne), une enseigne jamais visitee, un Auchan archive.
        foreach (['Lidl Autreville' => 'Lidl', 'Norma Exempleville' => 'Norma', 'Auchan Ancienville' => 'Auchan'] as $name => $chain) {
            $this->fixture->stores[$name] = (new CourseStore())->setUser($this->user)->setEncryptedName($encryption->encrypt($name))->setChain($chain)->setCountry('FR');
            $this->manager->persist($this->fixture->stores[$name]);
        }
        $this->fixture->stores['Auchan Ancienville']->archive();
        static::getContainer()->get(CourseSettingsRepository::class)->forUser($this->user)->setAiPlanChosen(15)->setAiPlanPaid(15)->setDayPricesEnabled(true);
        $this->manager->flush();
        $this->client->loginUser($this->user);
    }

    public function testAShopIsAskedOnlyAboutWhatItsChainHasAlreadySold(): void
    {
        $offer = $this->json('GET', '/prices');
        $names = array_column($offer['lines'], 'name', 'id');
        $asked = [];
        foreach ($offer['shops'] as $shop) {
            $lines = array_map(static fn (string $id): string => $names[$id], $shop['lines']);
            sort($lines);
            $asked[$shop['name']] = $lines;
            self::assertGreaterThan(0, $shop['max']);
        }
        // Le Lidl jamais visite est interroge sur les articles de l'autre Lidl, prix anciens compris (farine); Norma ne
        // l'est pas; le magasin archive n'est pas propose. Un type de produit compte des qu'un de ses articles a un
        // prix.
        $lidl = ['Beurre doux', 'Coquillettes', 'Coquillettes', 'Farine', 'Lait demi-écrémé', 'Pommes', 'Pommes', 'Pâté de campagne', 'Œufs'];
        self::assertSame(['Lidl Autreville' => $lidl, 'Lidl Exempleville' => $lidl, 'Auchan Exempleville' => ['Café moulu', 'Coquillettes', 'Coquillettes']], $asked);
        self::assertSame(['Bougies d\'anniversaire'], $offer['free']);
        self::assertSame([15.0, 15.0, 6], [(float) $offer['limit'], (float) $offer['remaining'], $offer['most']]);
        self::assertSame([], FakeProductAiClient::$asked);

        // La demande envoyee porte ces lignes-la, et son cout reserve est celui qui etait annonce.
        $this->answer([]);
        $list = $this->manager->getRepository(CourseShoppingList::class)->findOneBy(['publicId' => $this->fixture->list->getPublicId()]);
        self::assertNotNull($list);
        self::assertNotNull($list->getUser());
        $summary = $this->finder()->refresh($list->getUser(), $list, [$this->id('Auchan'), $this->id('Norma Exempleville')]);
        $list->markPricesRefreshed(null);
        $this->manager->flush();
        self::assertSame([1, 3, 3, 0], [$summary['calls'], $summary['items'], $summary['asked'], $summary['found']]);
        // Deux magasins de suite: meme outil, memes consignes, relus dans le cache.
        self::assertCount(1, array_unique(array_column(FakeProductAiClient::$asked, 'prefix')));
        self::assertSame(['Coquillettes', 'Coquillettes', 'Café moulu'], array_column($this->products(FakeProductAiClient::$asked[0]['instruction']), 'usual_name'));

        // Rien a demander: refus avant tout envoi.
        $this->json('POST', '/prices', ['stores' => [$this->id('Norma Exempleville')]], 422);
        self::assertStringContainsString('déjà connu', $this->error());
    }

    /** Tout ce que la recherche envoie est dit dans sa fenetre et sur la page de confidentialite. */
    public function testWhatIsSentIsSaidInTheWindowAndOnThePrivacyPage(): void
    {
        $this->fixture->articles['combino']->setBarcode('4056489000011')->setEncryptedPrecision(static::getContainer()->get(\App\Service\BankEncryptionService::class)->encrypt('au blé dur'));
        $this->manager->flush();
        $this->answer([]);
        $list = $this->manager->getRepository(CourseShoppingList::class)->findOneBy(['publicId' => $this->fixture->list->getPublicId()]);
        self::assertNotNull($list?->getUser());
        $this->finder()->refresh($list->getUser(), $list, [$this->id('Lidl')]);
        $instruction = FakeProductAiClient::$asked[0]['instruction'];
        $products = $this->products($instruction);
        $words = [
            'usual_name' => 'type de produit', 'compared_per' => 'unité de comparaison', 'must_be' => 'marque voulue', 'brand' => 'marque', 'variety' => 'précision', 'content' => 'contenu du paquet',
            'barcode' => 'code-barres', 'bought_here' => 'prix est déjà connu', 'chain' => 'enseigne', 'town' => 'commune', 'country' => 'pays', 'date' => 'date du jour',
        ];
        $sent = array_unique(['chain', 'town', 'country', 'date', ...array_merge(...array_map(array_keys(...), $products)), ...array_merge(...array_map(array_keys(...), array_merge(...array_column($products, 'known_articles'))))]);
        self::assertSame([], array_diff($sent, ['id', 'known_articles', 'article'], array_keys($words)));
        self::assertSame([], array_diff(['compared_per', 'must_be', 'variety', 'barcode', 'bought_here'], $sent));
        $window = $this->client->request('GET', '/courses/shopping-lists/' . $this->fixture->list->getPublicId())->filter('[x-ref="priceDialog"]')->text();
        $page = $this->client->request('GET', '/privacy-policy')->filter('#services')->text();
        foreach ($words as $word) {
            self::assertStringContainsString($word, $window);
            self::assertStringContainsString($word, $page);
        }
    }

    public function testNothingCountsBeforeTheAnswerThenAcceptedPricesCountThatDayOnly(): void
    {
        $before = $this->json('GET', '/state');
        $this->search();

        // En attente: la liste, le catalogue et les comparaisons sont les memes qu'avant.
        $waiting = $this->json('GET', '/state');
        self::assertSame($this->figures($before), $this->figures($waiting));
        self::assertSame(['waiting', 3, 12], [$waiting['list']['dayPrices']['status'], $waiting['list']['dayPrices']['found'], $waiting['list']['dayPrices']['asked']]);
        self::assertSame([], $this->webPrices());

        $result = $this->json('GET', '/prices/result');
        $shops = array_column($result['shops'], null, 'name');
        self::assertCount(8, $shops['Lidl Exempleville']['missed']);
        self::assertSame('Enseigne sans prix en ligne.', $shops['Lidl Exempleville']['missed'][0]['note']);
        $found = $shops['Lidl Exempleville']['found'][0];
        self::assertSame(['Coquillettes', '1,50 €', '500 g', '3,00 € / kg', 'https://www.lidl.example/coquillettes', 'lidl.example'], [$found['name'], $found['price'], $found['content'], $found['measure'], $found['url'], $found['site']]);
        self::assertStringStartsWith('Sûr', $found['confidence']);
        // La remarque de Claude sur un prix trouve est montree avec lui, et gardee chiffree.
        self::assertSame('Prix d\'un autre magasin de l\'enseigne.', $found['note']);
        self::assertSame('', array_column($shops['Auchan Exempleville']['found'], 'note', 'name')['Café moulu']);
        self::assertStringNotContainsString('autre magasin', (string) json_encode($this->manager->getConnection()->fetchFirstColumn("SELECT encrypted_label FROM course_price_observation WHERE origin = 'day_prices'")));
        self::assertStringStartsWith('Moins sûr', array_column($shops['Auchan Exempleville']['found'], 'confidence', 'name')['Café moulu']);

        // Avant et apres: chez Lidl les Combino sont passees de 0,89 € a 1,50 €; Auchan vend un paquet a 0,70 €.
        $effect = $result['effect'];
        $changes = [];
        foreach ($effect['changes'] as $change) {
            // Deux lignes de coquillettes: la premiere sans article choisi, la seconde pour Panzani seulement.
            $changes[$change['name'] . (str_contains((string) ($change['before']['article'] ?? ''), 'Panzani') ? ' Panzani' : '')] = $change;
        }
        $pasta = $changes['Coquillettes'];
        self::assertSame(['store', 'Lidl Exempleville', 1.78, 'Auchan Exempleville', 1.4], [$pasta['kind'], $pasta['before']['store'], $pasta['before']['total'], $pasta['after']['store'], $pasta['after']['total']]);
        self::assertEquals([3.0, 1.6], [$pasta['kept'], $pasta['saving']]);
        self::assertTrue($pasta['after']['web']);
        self::assertEqualsWithDelta($effect['saving'], $effect['kept'] - $effect['after'], 0.001);
        self::assertEqualsWithDelta(1.22, $effect['kept'] - $effect['recorded'], 0.001);
        self::assertSame($this->figures($before), $this->figures($this->json('GET', '/state')));

        // Accepte: les prix comptent, et l'annonce est tenue.
        $state = $this->json('POST', '/prices/decision', ['search' => $result['search'], 'keep' => $this->foundIds($result)]);
        self::assertSame('accepted', $state['list']['dayPrices']['status']);
        self::assertSame($effect['storesAfter'], array_column($state['routes'][$state['advised'] - 1]['stores'], 'name'));
        $line = $this->line($state, 'Coquillettes', null);
        self::assertSame(['web', 1.4], [$line['prices'][$this->id('Auchan')]['src'], $line['prices'][$this->id('Auchan')]['total']]);
        // Le prix de l'article connu remplace celui du ticket, meme plus haut.
        self::assertNotSame(1.78, $line['prices'][$this->id('Lidl')]['total']);
        // La copie de l'appareil garde de quoi revenir aux prix releves demain sans reseau; le releve hors ligne n'a
        // aucun prix du web.
        self::assertSame(1.78, $line['recorded']['prices'][$this->id('Lidl')]['total']);
        $this->client->request('GET', '/courses/shop/price-book');
        self::assertStringNotContainsString('"src":"web"', (string) $this->client->getResponse()->getContent());
        self::assertSame('accepted', $this->json('GET', '/prices/result')['status']);
        self::assertTrue($this->json('GET', '/prices/result')['shops'][0]['found'][0]['kept']);

        // Le lendemain: retour aux prix releves, partout, et plus rien a accepter.
        $this->manager->getConnection()->executeStatement("UPDATE course_price_observation SET observed_on = ? WHERE origin = 'day_prices'", [(new \DateTimeImmutable('yesterday'))->format('Y-m-d')]);
        $this->manager->clear();
        static::getContainer()->get(CourseCatalog::class)->reset();
        $tomorrow = $this->json('GET', '/state');
        self::assertSame($this->figures($before), $this->figures($tomorrow));
        self::assertNull($tomorrow['list']['dayPrices']);
        $this->json('GET', '/prices/result', null, 404);
        $this->json('POST', '/prices/decision', ['search' => $result['search'], 'keep' => $this->foundIds($result)], 422);
        self::assertStringContainsString('jour même', $this->error());
    }

    public function testRefusedPricesAreKeptWithTheirSourceAndNeverCount(): void
    {
        $before = $this->json('GET', '/state');
        $this->search();
        $search = $this->json('GET', '/prices/result')['search'];
        $state = $this->json('POST', '/prices/decision', ['search' => $search, 'keep' => []]);
        self::assertSame('refused', $state['list']['dayPrices']['status']);
        self::assertSame($this->figures($before), $this->figures($state));
        self::assertSame([], $this->webPrices());
        $kept = static::getContainer()->get(CoursePriceObservationRepository::class)->findBySource($this->user, CoursePriceObservation::SOURCE_WEB_REFUSED);
        self::assertCount(3, $kept);
        self::assertStringStartsWith('https://', (string) $kept[0]->getSourceUrl());
        self::assertNull($this->json('GET', '/prices/result')['effect']);

        // Une nouvelle recherche se propose a son tour; la reference de l'ancienne ne vaut plus.
        usleep(2000);
        $this->search();
        $this->json('POST', '/prices/decision', ['search' => $search, 'keep' => [1]], 422);
        self::assertSame('waiting', $this->json('GET', '/state')['list']['dayPrices']['status']);
    }

    public function testPricesAreKeptOneByOneAndTheComparisonFollowsTheTickedOnes(): void
    {
        $before = $this->json('GET', '/state');
        $this->search();
        $result = $this->json('GET', '/prices/result');
        $shops = array_column($result['shops'], null, 'name');
        $lidl = $shops['Lidl Exempleville']['found'][0]['id'];
        $all = $this->foundIds($result);

        // Seul le Combino de Lidl, plus cher qu'au ticket: Auchan garde son prix releve.
        $one = $this->json('GET', '/prices/result?kept=' . $lidl);
        self::assertNotSame($result['effect'], $one['effect']);
        self::assertSame([], array_filter($one['effect']['changes'], static fn (array $change): bool => ($change['after']['web'] ?? false) && $change['after']['store'] !== 'Lidl Exempleville'));
        self::assertNull($this->json('GET', '/prices/result?kept=')['effect']);
        self::assertSame($this->figures($before), $this->figures($this->json('GET', '/state')));

        $this->json('POST', '/prices/decision', ['search' => $result['search'], 'keep' => [$lidl, 999999]], 422);
        $this->json('POST', '/prices/decision', ['search' => $result['search']], 422);
        self::assertSame([], $this->webPrices());

        $state = $this->json('POST', '/prices/decision', ['search' => $result['search'], 'keep' => [$lidl]]);
        self::assertSame(['accepted', 1, 3], [$state['list']['dayPrices']['status'], $state['list']['dayPrices']['kept'], $state['list']['dayPrices']['found']]);
        self::assertSame([$lidl], array_map(static fn (CoursePriceObservation $price): int => (int) $price->getId(), $this->webPrices()));
        $refused = static::getContainer()->get(CoursePriceObservationRepository::class)->findBySource($this->user, CoursePriceObservation::SOURCE_WEB_REFUSED);
        self::assertCount(2, $refused);
        self::assertStringStartsWith('https://', (string) $refused[0]->getSourceUrl());
        // La fenetre rouverte dit ce qui a ete retenu, avec le meme avant / apres; la meme reponse renvoyee passe.
        $after = $this->json('GET', '/prices/result');
        self::assertSame($one['effect'], $after['effect']);
        self::assertCount(1, array_filter(array_merge(...array_column($after['shops'], 'found')), static fn (array $row): bool => $row['kept']));
        $this->json('POST', '/prices/decision', ['search' => $result['search'], 'keep' => [$lidl]]);

        // La reponse se change le jour meme, sans nouvelle recherche: un prix refuse est repris, un prix retenu ecarte.
        self::assertSame($result['effect'], $this->json('GET', '/prices/result?kept=' . implode(',', $all))['effect']);
        self::assertCount(1, $this->webPrices(), 'Cocher ne compte pas: seule la reponse compte.');
        $state = $this->json('POST', '/prices/decision', ['search' => $result['search'], 'keep' => $all]);
        self::assertSame(['accepted', 3], [$state['list']['dayPrices']['status'], $state['list']['dayPrices']['kept']]);
        self::assertCount(3, $this->webPrices());
        $state = $this->json('POST', '/prices/decision', ['search' => $result['search'], 'keep' => []]);
        self::assertSame(['refused', 0], [$state['list']['dayPrices']['status'], $state['list']['dayPrices']['kept']]);
        self::assertSame($this->figures($before), $this->figures($state));
        self::assertSame([], $this->webPrices());
        self::assertSame($one['effect'], $this->json('GET', '/prices/result?kept=' . $lidl)['effect']);
        self::assertSame('accepted', $this->json('POST', '/prices/decision', ['search' => $result['search'], 'keep' => [$lidl]])['list']['dayPrices']['status']);
    }

    /**
     * @param array<string, mixed> $result
     * @return list<int>
     */
    private function foundIds(array $result): array
    {
        return array_column(array_merge(...array_column($result['shops'], 'found')), 'id');
    }

    public function testAnotherAccountOrAMissingTokenChangesNothing(): void
    {
        $this->search();
        $search = $this->json('GET', '/prices/result')['search'];
        $this->client->request('POST', $this->url('/prices/decision'), server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['search' => $search, 'keep' => [1]]));
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->webPrices());

        $other = $this->account('voisin');
        $this->client->loginUser($other);
        $this->json('GET', '/prices', null, 404);
        $this->json('GET', '/prices/result', null, 404);
        $this->json('POST', '/prices/decision', ['search' => $search, 'keep' => [1]], 404);
        self::assertSame([], $this->webPrices());
    }

    public function testWithoutEnoughBudgetNothingIsAskedAndTheReasonIsGiven(): void
    {
        $this->answer([]);
        $this->manager->getConnection()->insert('course_ai_usage', ['user_id' => $this->user->getId(), 'public_id' => str_repeat('0', 26), 'model' => 'test', 'trigger_kind' => 'manual', 'status' => 'ok', 'estimated_cost' => '14.9900', 'purpose' => 'prices', 'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
        self::assertEqualsWithDelta(0.01, $this->json('GET', '/prices')['remaining'], 0.0001);
        $summary = $this->finder()->refresh($this->user, $this->fixture->list, [$this->id('Lidl')]);
        self::assertSame(0, $summary['calls']);
        self::assertStringContainsString('Budget Claude du mois', $this->finder()->errors()[0]);
        self::assertSame([], FakeProductAiClient::$asked);
        self::assertNull($this->json('GET', '/state')['list']['dayPrices']);
    }

    /**
     * Le compte rendu est garde sur la liste et montre a l'ecran: une panne du serveur n'y met pas son message
     * technique.
     */
    public function testAServerFailureIsReportedWithoutItsTechnicalMessage(): void
    {
        $list = $this->fixture->list->getPublicId();
        $command = new \Symfony\Component\Console\Tester\CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel))->find('app:courses:day-prices'));
        FakeProductAiClient::$asker = static fn () => throw new \LogicException('SQLSTATE[HY000] /srv/secret/data.db');
        $command->execute(['--list' => $list, '--store' => [$this->id('Lidl')]]);
        $note = (string) json_encode($this->json('GET', '/state')['list']['dayPrices'], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        self::assertStringContainsString('erreur inattendue du serveur', $note . $command->getDisplay());
        self::assertDoesNotMatchRegularExpression('/SQLSTATE|secret/', $note . $command->getDisplay());
        // Un echec prevu garde sa phrase.
        FakeProductAiClient::$asker = null;
        $command->execute(['--list' => $list, '--store' => [$this->id('Lidl')]]);
        self::assertStringContainsString('pas configurée', (string) preg_replace('/\s+/', ' ', $command->getDisplay()));
    }

    /**
     * Deux appareils a la meme seconde, ou la commande lancee pendant une recherche: une seule recherche payante part
     * par liste.
     */
    public function testASecondSearchOfTheSameListNeverStartsWhileOneRuns(): void
    {
        $this->answer([]);
        $list = $this->fixture->list->getPublicId();
        $queue = static::getContainer()->get(\App\Service\Course\CourseQueue::class);
        $command = new \Symfony\Component\Console\Tester\CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel))->find('app:courses:day-prices'));
        $locks = [$queue->taskLock('day_prices_' . $list), $queue->taskLock('day_prices_ask_' . $list)];
        foreach ($locks as $lock) {
            self::assertTrue($lock->acquire());
        }
        try {
            $this->json('POST', '/prices', ['stores' => [$this->id('Lidl')]], 422);
            self::assertStringContainsString('déjà en cours', $this->error());
            self::assertSame(0, $command->execute(['--list' => $list, '--store' => [$this->id('Lidl')]]));
            self::assertStringContainsString('déjà en cours', $command->getDisplay());
            self::assertSame([], FakeProductAiClient::$asked);
            // Le compte rendu de la recherche en cours n'est pas ecrit a sa place.
            self::assertNull($this->json('GET', '/state')['list']['dayPrices']);
        } finally {
            foreach ($locks as $lock) {
                $lock->release();
            }
        }
        self::assertSame(0, $command->execute(['--list' => $list, '--store' => [$this->id('Lidl')]]));
        self::assertCount(1, FakeProductAiClient::$asked);
        // La file lance la meme commande: elle n'est pas arretee par son propre verrou.
        static::getContainer()->get(\App\MessageHandler\Course\FindDayPricesHandler::class)(new \App\Message\Course\FindDayPrices($list, [$this->id('Lidl')]));
        self::assertCount(2, FakeProductAiClient::$asked);
    }

    private function search(): void
    {
        $this->answer([
            'Lidl' => ['Coquillettes' => ['brand' => 'Combino', 'price' => 1.50, 'label' => 'Combino Coquillettes', 'content_quantity' => 500, 'content_unit' => 'g', 'source_url' => 'https://www.lidl.example/coquillettes', 'confidence' => 'high', 'note' => 'Prix d\'un autre magasin de l\'enseigne.']],
            'Auchan' => [
                'Coquillettes' => ['brand' => null, 'price' => 0.70, 'label' => 'Auchan Coquillettes', 'content_quantity' => 500, 'content_unit' => 'g', 'source_url' => 'https://www.auchan.example/coquillettes', 'confidence' => 'high'],
                'Café moulu' => ['brand' => null, 'price' => 2.90, 'label' => 'Café moulu', 'content_quantity' => 250, 'content_unit' => 'g', 'source_url' => 'https://www.auchan.example/cafe', 'confidence' => 'medium'],
            ],
        ]);
        // Relus: les requetes d'avant ont vide le gestionnaire d'entites.
        $list = $this->manager->getRepository(CourseShoppingList::class)->findOneBy(['publicId' => $this->fixture->list->getPublicId()]);
        self::assertNotNull($list);
        self::assertNotNull($list->getUser());
        static::getContainer()->get(CourseCatalog::class)->reset();
        $summary = $this->finder()->refresh($list->getUser(), $list, [$this->id('Lidl'), $this->id('Auchan')]);
        $list->markPricesRefreshed(null);
        $this->manager->flush();
        self::assertSame([3, 12, []], [$summary['found'], $summary['asked'], $this->finder()->errors()]);
    }

    /**
     * Reponse de Claude: par enseigne et nom usuel, le prix trouve (premiere ligne de ce nom, sans article impose).
     *
     * @param array<string, array<string, array<string, mixed>>> $prices
     */
    private function answer(array $prices): void
    {
        FakeProductAiClient::$asker = function (string $tool, string $instruction) use ($prices): array {
            $chain = preg_match('/"chain":"([^"]+)"/', $instruction, $match) === 1 ? $match[1] : '';
            $rows = [];
            $done = [];
            foreach ($this->products($instruction) as $product) {
                $hit = !isset($product['must_be']) && !isset($done[$product['usual_name']]) ? ($prices[$chain][$product['usual_name']] ?? null) : null;
                $done[$product['usual_name']] = $hit !== null || isset($done[$product['usual_name']]) ? true : null;
                $article = null;
                foreach ($product['known_articles'] ?? [] as $known) {
                    $article = $hit !== null && $hit['brand'] !== null && ($known['brand'] ?? null) === $hit['brand'] ? $known['article'] : $article;
                }
                $rows[] = ['id' => $product['id'], 'found' => $hit !== null, 'article' => $article, 'price_unit' => 'piece', 'unit_count' => null, 'discounted' => false, 'note' => $hit === null ? 'Enseigne sans prix en ligne.' : ($hit['note'] ?? null)]
                    + array_diff_key($hit ?? ['label' => null, 'price' => null, 'content_quantity' => null, 'content_unit' => null, 'source_url' => null, 'confidence' => 'low'], ['brand' => true]);
            }

            return ['prices' => $rows];
        };
    }

    /** @return list<array<string, mixed>> */
    private function products(string $instruction): array
    {
        return json_decode(substr($instruction, strpos($instruction, "Products:\n") + 10), true, 512, JSON_THROW_ON_ERROR);
    }

    private function finder(): CourseDayPriceFinder
    {
        return static::getContainer()->get(CourseDayPriceFinder::class);
    }

    private function account(string $name): User
    {
        $user = (new User())->setUsername($name)->setPassword('test-password')->setEmail($name . '@example.test')->setEmailVerified(true);
        $this->manager->persist($user);
        $this->manager->flush();

        return $user;
    }

    private function id(string $store): string
    {
        return $this->fixture->stores[$store]->getPublicId();
    }

    private function url(string $suffix): string
    {
        return '/courses/shop/lists/' . $this->fixture->list->getPublicId() . $suffix;
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function json(string $method, string $suffix, ?array $body = null, int $status = 200): array
    {
        $server = [];
        if ($method === 'POST') {
            $this->client->request('GET', '/courses/shop/token');
            $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => json_decode((string) $this->client->getResponse()->getContent(), true)['token']];
        }
        $this->client->request($method, $this->url($suffix), server: $server, content: $body !== null ? json_encode($body, JSON_THROW_ON_ERROR) : null);
        self::assertResponseStatusCodeSame($status);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function error(): string
    {
        return (string) (json_decode((string) $this->client->getResponse()->getContent(), true)['error'] ?? '');
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    private function line(array $state, string $name, ?string $article): array
    {
        foreach ($state['items'] as $item) {
            if ($item['name'] === $name && $item['article'] === $article) {
                return $item;
            }
        }
        self::fail('Ligne absente: ' . $name);
    }

    /**
     * Tout ce qui chiffre la liste, et le catalogue.
     *
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    private function figures(array $state): array
    {
        $catalog = static::getContainer()->get(CourseCatalog::class);
        $catalog->reset();

        $figures = array_intersect_key($state, array_flip(['items', 'single', 'routes', 'advised', 'stale', 'unpriced'])) + ['catalog' => json_encode($catalog->clientData($this->user))];
        // La requete suivante relit tout, comme dans l'application.
        $catalog->reset();

        return $figures;
    }

    /** @return CoursePriceObservation[] prix du web acceptes */
    private function webPrices(): array
    {
        return static::getContainer()->get(CoursePriceObservationRepository::class)->findBySource($this->user, CoursePriceObservation::SOURCE_WEB);
    }
}
