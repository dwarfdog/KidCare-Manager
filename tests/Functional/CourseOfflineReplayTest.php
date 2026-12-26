<?php

namespace App\Tests\Functional;

use App\Entity\CourseOfflineConflict;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseShoppingList;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseSubcategorySeeder;
use App\Tests\Support\CatalogueFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Courses sans reseau: le rejeu des actions gardees sur l'appareil (POST /courses/shop/replay), la fusion reglage par
 * reglage, les conflits et leur ecran, les refus, la photo de ticket envoyee plus tard.
 *
 * Tout est invente: aucun extrait d'un vrai ticket.
 */
final class CourseOfflineReplayTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $token = '';

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $manager = $this->em();
        $metadata = $manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testABatchIsAppliedInOrderOnceAndTemporaryIdsLeadToTheRealOnes(): void
    {
        [$user, $fixture] = $this->account('rejeu');
        $mimolette = 'g' . $fixture->types['Mimolette']->getPublicId();
        $batch = [
            ['id' => 'a-1', 'at' => self::moment(-600), 'op' => 'list.create', 'tempId' => 'tmp-liste', 'name' => 'Liste du marché'],
            ['id' => 'a-2', 'at' => self::moment(-590), 'op' => 'add', 'list' => 'tmp-liste', 'tempId' => 'tmp-ligne-1', 'key' => $mimolette, 'quantity' => 2],
            ['id' => 'a-3', 'at' => self::moment(-580), 'op' => 'product.create', 'tempId' => 'tmp-produit', 'fields' => ['name' => 'YAOURT NATURE X4', 'usualName' => 'Yaourts nature', 'brand' => 'Danone', 'defaultUnit' => 'piece', 'unitCount' => '4', 'unitQuantity' => '125', 'contentUnit' => 'g']],
            ['id' => 'a-4', 'at' => self::moment(-570), 'op' => 'add', 'list' => 'tmp-liste', 'tempId' => 'tmp-ligne-2', 'key' => 'ptmp-produit'],
            ['id' => 'a-5', 'at' => self::moment(-560), 'op' => 'product.edit', 'target' => 'tmp-produit', 'fields' => ['precision' => 'brassé', 'deposit' => '0,15'], 'base' => ['precision' => '', 'deposit' => '']],
            ['id' => 'a-6', 'at' => self::moment(-550), 'op' => 'check', 'list' => 'tmp-liste', 'item' => 'tmp-ligne-1'],
            ['id' => 'a-7', 'at' => self::moment(-540), 'op' => 'list.rename', 'list' => 'tmp-liste', 'name' => 'Samedi', 'base' => ['name' => 'Liste du marché']],
        ];
        $result = $this->replay($batch);
        self::assertResponseIsSuccessful();
        self::assertSame(['a-1', 'a-2', 'a-3', 'a-4', 'a-5', 'a-6', 'a-7'], $result['applied']);
        self::assertSame([], $result['rejected']);
        self::assertSame([], $result['conflicted']);
        self::assertSame(0, $result['conflicts']);
        $listId = $result['idMap']['tmp-liste'];
        $productId = $result['idMap']['tmp-produit'];
        self::assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/', $listId);
        $state = $result['lists'][$listId];
        self::assertSame('Samedi', $state['list']['name']);
        self::assertCount(2, $state['items']);
        $byId = array_column($state['items'], null, 'id');
        self::assertTrue($byId[$result['idMap']['tmp-ligne-1']]['checked']);
        self::assertEquals(2, $byId[$result['idMap']['tmp-ligne-1']]['qty']);
        // L'article cree sans reseau a rejoint un type: sa ligne designe ce type, cet article.
        $line = $byId[$result['idMap']['tmp-ligne-2']];
        self::assertSame($productId, $line['article']);
        self::assertStringStartsWith('g', $line['key']);

        $product = $this->product($user, $productId);
        self::assertSame('brassé', $this->secret($product->getEncryptedPrecision()));
        self::assertSame('Danone', $this->secret($product->getEncryptedBrand()));
        self::assertEquals(4, $product->getUnitCount());
        self::assertEquals(500, $product->getPackageQuantity());
        self::assertSame([0.15, true], [$product->getDepositAmount(), $product->isDepositByUser()]);
        self::assertSame('Yaourts nature', $this->secret($product->getGroup()->getEncryptedName()));

        // Le meme lot renvoye apres une coupure en plein envoi: rien n'est refait, les identifiants sont les memes.
        $again = $this->replay($batch);
        self::assertSame(['a-1', 'a-2', 'a-3', 'a-4', 'a-5', 'a-6', 'a-7'], $again['applied']);
        self::assertSame($listId, $again['idMap']['tmp-liste']);
        self::assertSame($productId, $again['idMap']['tmp-produit']);
        self::assertCount(2, $again['lists'][$listId]['items']);
        self::assertSame($state['version'], $again['lists'][$listId]['version']);
        self::assertCount(1, $this->em()->getRepository(CourseShoppingList::class)->findBy(['user' => $this->user('rejeu')]));
        self::assertCount(count($fixture->articles) + 1, $this->em()->getRepository(CourseProduct::class)->findBy(['user' => $this->user('rejeu')]));

        // Archiver la liste sans reseau: faite; la renommer ensuite est un conflit (rien n'est ecrase), et une
        // liste modifiee ailleurs entre-temps n'est pas archivee sans demander.
        $late = $this->replay([
            ['id' => 'b-1', 'at' => self::moment(-60), 'op' => 'list.create', 'tempId' => 'tmp-2', 'name' => ''],
            ['id' => 'b-2', 'at' => self::moment(-50), 'op' => 'list.archive', 'list' => $listId, 'base' => ['version' => $again['lists'][$listId]['version'] - 1]],
            ['id' => 'b-3', 'at' => self::moment(-40), 'op' => 'list.archive', 'list' => 'tmp-2', 'base' => ['version' => 0]],
        ]);
        self::assertSame(['b-1', 'b-3'], $late['applied']);
        self::assertSame([['id' => 'b-2', 'count' => 1]], $late['conflicted']);
        self::assertSame(1, $late['conflicts']);
        self::assertFalse($this->em()->getRepository(CourseShoppingList::class)->findOneBy(['publicId' => $listId])->isArchived());
        self::assertTrue($this->em()->getRepository(CourseShoppingList::class)->findOneBy(['publicId' => $late['idMap']['tmp-2']])->isArchived());
        $crawler = $this->client->request('GET', '/courses/conflicts');
        self::assertSelectorTextContains('[data-conflict="edited"]', 'Samedi');
        $this->client->submit($crawler->filter('[data-conflict="edited"] [data-conflict-choose="mine"]')->form());
        self::assertTrue($this->em()->getRepository(CourseShoppingList::class)->findOneBy(['publicId' => $listId])->isArchived());
        $after = $this->replay([['id' => 'b-4', 'at' => self::moment(-10), 'op' => 'list.rename', 'list' => $listId, 'name' => 'Dimanche', 'base' => ['name' => 'Samedi']]]);
        self::assertSame([['id' => 'b-4', 'count' => 1]], $after['conflicted']);
        self::assertSame('Samedi', $this->em()->getRepository(CourseShoppingList::class)->findOneBy(['publicId' => $listId])->getName());
    }

    public function testDifferentFieldsMergeAndTheSameFieldIsAConflictSettledEitherWay(): void
    {
        [$user, $fixture] = $this->account('fusion');
        $emmental = $fixture->articles['emmental']->getPublicId();
        $typeKey = 'g' . $fixture->types['Emmental']->getPublicId();
        // Entre-temps, sur le serveur: la marque de l'article et l'unite de comparaison du type ont change.
        $this->change($user, $emmental, static fn (CourseProduct $product, BankEncryptionService $encryption) => $product->setEncryptedBrand($encryption->encrypt('Président')));
        $this->change($user, $emmental, static fn (CourseProduct $product) => $product->getGroup()->setCompare('unit', 'sachet'));

        $noted = self::moment(-900);
        $result = $this->replay([
            // Marque changee des deux cotes: conflit. Precision et contenu: changes seulement ici, appliques.
            ['id' => 'c-1', 'at' => $noted, 'op' => 'product.edit', 'target' => $emmental, 'fields' => ['brand' => 'Entremont Bio', 'precision' => 'râpé fin', 'unitCount' => '2', 'unitQuantity' => '200', 'contentUnit' => 'g'], 'base' => ['brand' => 'Entremont', 'precision' => 'râpé', 'unitCount' => '', 'unitQuantity' => '250', 'contentUnit' => 'g']],
            // Unite de comparaison changee des deux cotes: conflit. Sous-categorie: changee seulement ici.
            ['id' => 'c-2', 'at' => self::moment(-800), 'op' => 'type.edit', 'target' => $typeKey, 'fields' => ['compareUnit' => 'l', 'compareLabel' => ''], 'base' => ['compareUnit' => 'kg', 'compareLabel' => '']],
        ]);
        self::assertSame([], $result['applied']);
        self::assertSame([['id' => 'c-1', 'count' => 1], ['id' => 'c-2', 'count' => 1]], $result['conflicted']);
        self::assertSame(2, $result['conflicts']);
        $product = $this->product($user, $emmental);
        self::assertSame('Président', $this->secret($product->getEncryptedBrand()), 'la valeur du serveur n\'est pas ecrasee');
        self::assertSame('râpé fin', $this->secret($product->getEncryptedPrecision()), 'un reglage change d\'un seul cote est applique');
        self::assertEquals(2, $product->getUnitCount());
        self::assertEquals(400, $product->getPackageQuantity());
        self::assertSame('unit', $product->getGroup()->getCompareUnit());

        // L'ecran montre les deux valeurs et leurs dates; le menu de Courses compte les conflits.
        $crawler = $this->client->request('GET', '/courses/conflicts');
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('[data-conflict="field"]'));
        $brand = $crawler->filter('[data-conflict="field"]')->eq(0);
        self::assertStringContainsString('Marque', $brand->text());
        self::assertStringContainsString('Entremont Bio', $brand->filter('[data-conflict-mine]')->text());
        self::assertStringContainsString('Président', $brand->filter('[data-conflict-theirs]')->text());
        // Le jour ou c'etait note: hier, dans le premier quart d'heure du jour.
        self::assertStringContainsString(date('d/m/Y', (int) strtotime($noted)), $brand->filter('[data-conflict-mine]')->text());
        self::assertStringContainsString('Au litre', $crawler->filter('[data-conflict="field"]')->eq(1)->filter('[data-conflict-mine]')->text());
        self::assertStringContainsString('À l\'unité (sachet)', $crawler->filter('[data-conflict="field"]')->eq(1)->filter('[data-conflict-theirs]')->text());
        self::assertStringContainsString('2 conflits ou refus à régler', (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', '/courses/conflicts/count');
        self::assertSame(2, json_decode((string) $this->client->getResponse()->getContent(), true)['count']);

        // « Garder ma valeur » pour la marque: appliquee par les memes services que le formulaire.
        $crawler = $this->client->request('GET', '/courses/conflicts');
        $this->client->submit($crawler->filter('[data-conflict="field"]')->eq(0)->filter('[data-conflict-choose="mine"]')->form());
        self::assertResponseRedirects('/courses/conflicts');
        self::assertSame('Entremont Bio', $this->secret($this->product($user, $emmental)->getEncryptedBrand()));
        // « Garder la valeur du serveur » pour l'unite: rien ne change.
        $crawler = $this->client->request('GET', '/courses/conflicts');
        self::assertCount(1, $crawler->filter('[data-conflict="field"]'));
        $this->client->submit($crawler->filter('[data-conflict-choose="theirs"]')->form());
        self::assertSame('unit', $this->product($user, $emmental)->getGroup()->getCompareUnit());
        $crawler = $this->client->request('GET', '/courses/conflicts');
        self::assertCount(1, $crawler->filter('[data-conflicts-none]'));

        // Le meme changement deja fait sur le serveur n'est pas un conflit; le lot renvoye ne recree pas de conflit.
        $same = $this->replay([
            ['id' => 'c-1', 'at' => self::moment(-900), 'op' => 'product.edit', 'target' => $emmental, 'fields' => ['brand' => 'X'], 'base' => ['brand' => 'Y']],
            ['id' => 'c-3', 'at' => self::moment(-100), 'op' => 'product.edit', 'target' => $emmental, 'fields' => ['brand' => 'Entremont Bio'], 'base' => ['brand' => 'Entremont']],
        ]);
        self::assertSame(['c-3'], $same['applied']);
        self::assertSame([['id' => 'c-1', 'count' => 1]], $same['conflicted']);
        self::assertSame(0, $same['conflicts']);
    }

    public function testDeletingWhatWasEditedOrEditingWhatWasDeletedOverwritesNothing(): void
    {
        [$user, $fixture] = $this->account('suppression');
        $bougie = $fixture->articles['bougie']->getPublicId();
        $piles = $fixture->articles['piles']->getPublicId();
        $divers = $fixture->articles['divers']->getPublicId();
        // Entre-temps, sur le serveur: la bougie a recu une marque, les piles ont ete archivees.
        $this->change($user, $bougie, static fn (CourseProduct $product, BankEncryptionService $encryption) => $product->setEncryptedBrand($encryption->encrypt('Durance')));
        $this->change($user, $piles, static fn (CourseProduct $product) => $product->archive());

        $result = $this->replay([
            ['id' => 'd-1', 'at' => self::moment(-300), 'op' => 'product.delete', 'target' => $bougie, 'base' => ['name' => 'BOUGIE PARFUMEE', 'brand' => '', 'precision' => '']],
            ['id' => 'd-2', 'at' => self::moment(-200), 'op' => 'product.edit', 'target' => $piles, 'fields' => ['brand' => 'Varta'], 'base' => ['brand' => '']],
            // Rien n'a change sur le serveur: la suppression se fait (archive: l'article figure sur un ticket).
            ['id' => 'd-3', 'at' => self::moment(-100), 'op' => 'product.delete', 'target' => $divers, 'base' => ['name' => 'ARTICLE DIVERS', 'brand' => '']],
            // Deja archive sur le serveur: il n'y a plus rien a faire, et ce n'est pas un conflit.
            ['id' => 'd-4', 'at' => self::moment(-90), 'op' => 'product.delete', 'target' => $piles, 'base' => ['name' => 'PILES LR06 X8']],
        ]);
        self::assertSame(['d-3', 'd-4'], $result['applied']);
        self::assertSame([['id' => 'd-1', 'count' => 1], ['id' => 'd-2', 'count' => 1]], $result['conflicted']);
        self::assertFalse($this->product($user, $bougie)->isArchived());
        self::assertTrue($this->product($user, $piles)->isArchived());
        self::assertNull($this->product($user, $piles)->getEncryptedBrand());
        self::assertTrue($this->product($user, $divers)->isArchived());

        $crawler = $this->client->request('GET', '/courses/conflicts');
        $edited = $crawler->filter('[data-conflict="edited"]');
        self::assertStringContainsString('Marque : Durance', $edited->filter('[data-conflict-theirs]')->text());
        $deleted = $crawler->filter('[data-conflict="deleted"]');
        self::assertStringContainsString('Marque : Varta', $deleted->filter('[data-conflict-mine]')->text());
        self::assertStringContainsString('Article archivé', $deleted->filter('[data-conflict-theirs]')->text());

        // « Le garder »: la bougie reste. « Rétablir et appliquer »: les piles reviennent avec leur marque.
        $this->client->submit($edited->filter('[data-conflict-choose="theirs"]')->form());
        self::assertFalse($this->product($user, $bougie)->isArchived());
        $crawler = $this->client->request('GET', '/courses/conflicts');
        $this->client->submit($crawler->filter('[data-conflict="deleted"] [data-conflict-choose="mine"]')->form());
        self::assertFalse($this->product($user, $piles)->isArchived());
        self::assertSame('Varta', $this->secret($this->product($user, $piles)->getEncryptedBrand()));

        // « Le supprimer quand même », dans l'autre sens.
        $this->replay([['id' => 'd-5', 'at' => self::moment(-10), 'op' => 'product.delete', 'target' => $bougie, 'base' => ['brand' => '']]]);
        $crawler = $this->client->request('GET', '/courses/conflicts');
        $this->client->submit($crawler->filter('[data-conflict="edited"] [data-conflict-choose="mine"]')->form());
        self::assertTrue($this->product($user, $bougie)->isArchived());
    }

    public function testARefusedActionKeepsItsReasonUntilReadAndAnotherAccountsIdsAreRefused(): void
    {
        [$other, $theirs] = $this->account('voisin', false);
        $foreign = $theirs->articles['emmental']->getPublicId();
        $foreignList = (new CourseShoppingList())->setUser($other)->setName('Liste du voisin');
        $this->em()->persist($foreignList);
        $this->em()->flush();
        [$user, $fixture] = $this->account('refus');

        $result = $this->replay([
            ['id' => 'e-1', 'at' => self::moment(-500), 'op' => 'product.create', 'tempId' => 'tmp-x', 'fields' => ['name' => '', 'brand' => 'Sans nom', 'barcode' => '123']],
            ['id' => 'e-2', 'at' => self::moment(-400), 'op' => 'product.edit', 'target' => $foreign, 'fields' => ['brand' => 'Pirate'], 'base' => ['brand' => 'Entremont']],
            ['id' => 'e-3', 'at' => self::moment(-300), 'op' => 'add', 'list' => $foreignList->getPublicId(), 'tempId' => 'tmp-l', 'label' => 'Intrus'],
            ['id' => 'e-4', 'at' => self::moment(-200), 'op' => 'shelf.price', 'product' => $foreign, 'store' => $theirs->stores['Lidl']->getPublicId(), 'price' => '1,00', 'unit' => 'piece'],
            ['id' => 'e-5', 'at' => self::moment(-100), 'op' => 'product.delete', 'target' => $foreign, 'base' => []],
            ['id' => 'e-6', 'at' => self::moment(-90), 'op' => 'shelf.price', 'product' => $fixture->articles['lait']->getPublicId(), 'store' => $fixture->stores['Lidl']->getPublicId(), 'price' => 'cher', 'unit' => 'piece'],
            ['id' => 'e-7', 'at' => self::moment(-80), 'op' => 'list.archive', 'list' => $foreignList->getPublicId()],
            ['id' => 'e-8', 'at' => self::moment(-70), 'op' => 'danse'],
        ]);
        self::assertSame(['e-5', 'e-7'], $result['applied'], 'supprimer ce qui n\'existe pas pour ce compte ne fait rien');
        self::assertSame([['e-1', 'invalid'], ['e-3', 'gone'], ['e-4', 'gone'], ['e-6', 'invalid'], ['e-8', 'invalid']], array_map(static fn (array $row): array => [$row['id'], $row['reason']], $result['rejected']));
        self::assertStringContainsString('Le nom de l\'article est obligatoire.', $result['rejected'][0]['message']);
        self::assertStringContainsString('Un code-barres compte de 8 à 14 chiffres.', $result['rejected'][0]['message']);
        self::assertSame([['id' => 'e-2', 'count' => 1]], $result['conflicted']);
        // Le compte « voisin » est inchange.
        $neighbour = $this->product($this->user('voisin'), $foreign);
        self::assertSame('Entremont', $this->secret($neighbour->getEncryptedBrand()));
        self::assertFalse($neighbour->isArchived());
        $list = $this->em()->getRepository(CourseShoppingList::class)->findOneBy(['publicId' => $foreignList->getPublicId()]);
        self::assertFalse($list->isArchived());
        self::assertCount(0, $list->getItems());
        self::assertCount(0, $this->em()->getRepository(CoursePriceObservation::class)->findBy(['source' => CoursePriceObservation::SOURCE_SHELF]));

        // Les refus restent a l'ecran avec leur raison, jusqu'a « J'ai compris ».
        $crawler = $this->client->request('GET', '/courses/conflicts');
        // (Le geste sur une liste qui n'est pas a ce compte y figure aussi: rien n'est abandonne sans le dire.)
        self::assertCount(5, $crawler->filter('[data-conflict="rejected"]'));
        self::assertStringContainsString('1 geste fait sans réseau sur cette liste', implode(' ', $crawler->filter('[data-conflict="rejected"]')->each(static fn ($node): string => $node->text(null, true))));
        self::assertStringContainsString('Le nom de l\'article est obligatoire.', $crawler->filter('[data-conflict="rejected"] [data-conflict-message]')->eq(0)->text());
        self::assertCount(0, $crawler->filter('[data-conflict="rejected"] [data-conflict-choose="mine"]'));
        self::assertCount(1, $crawler->filter('[data-conflict="deleted"]'));
        self::assertCount(0, $crawler->filter('[data-conflict="deleted"] [data-conflict-choose="mine"]'));
        // Renvoye, le lot rend les memes refus sans en noter de nouveaux.
        $again = $this->replay([['id' => 'e-1', 'at' => self::moment(-500), 'op' => 'product.create', 'tempId' => 'tmp-x', 'fields' => ['name' => '']]]);
        self::assertSame('invalid', $again['rejected'][0]['reason']);
        self::assertSame(6, $again['conflicts']);
        foreach (range(1, 6) as $ignored) {
            $crawler = $this->client->request('GET', '/courses/conflicts');
            $this->client->submit($crawler->filter('[data-conflict-choose="theirs"]')->first()->form());
        }
        self::assertCount(1, $this->client->request('GET', '/courses/conflicts')->filter('[data-conflicts-none]'));
        // Le conflit d'un autre compte ne se regle pas d'ici.
        $mine = $this->em()->getRepository(CourseOfflineConflict::class)->findOneBy(['user' => $this->user('refus')]);
        $this->client->loginUser($this->user('voisin'));
        $this->client->request('POST', '/courses/conflicts/' . $mine->getPublicId() . '/resolve', ['choice' => 'theirs', '_token' => 'x']);
        self::assertResponseStatusCodeSame(403);

        // Sans jeton de securite, rien n'est rejoue.
        $this->client->request('POST', '/courses/shop/replay', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], (string) json_encode(['actions' => []]));
        self::assertResponseStatusCodeSame(403);
    }

    public function testAShelfPriceNotedWithoutNetworkIsDatedTheDayItWasNoted(): void
    {
        [$user, $fixture] = $this->account('rayon');
        $lait = $fixture->articles['lait']->getPublicId();
        $noted = new \DateTimeImmutable('-3 days 10:12');
        $batch = [
            ['id' => 'f-1', 'at' => $noted->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z'), 'op' => 'shelf.price', 'product' => $lait, 'store' => $fixture->stores['Auchan']->getPublicId(), 'price' => '1,09', 'unit' => 'piece'],
            ['id' => 'f-2', 'at' => $noted->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z'), 'op' => 'shelf.price', 'product' => $lait, 'store' => $fixture->stores['Lidl']->getPublicId(), 'price' => '0,89', 'unit' => 'piece', 'promo' => true],
        ];
        $result = $this->replay($batch);
        self::assertSame(['f-1', 'f-2'], $result['applied']);
        $this->replay($batch);
        $observations = $this->em()->getRepository(CoursePriceObservation::class)->findBy(['user' => $this->user('rayon'), 'source' => CoursePriceObservation::SOURCE_SHELF]);
        self::assertCount(1, $observations, 'renvoye, le prix n\'est pas note deux fois');
        self::assertSame($noted->format('Y-m-d'), $observations[0]->getObservedOn()->format('Y-m-d'));
        self::assertEquals(1.09, $observations[0]->getUnitPrice());
        $offers = $this->em()->getRepository(\App\Entity\CourseOffer::class)->findBy(['user' => $this->user('rayon')]);
        self::assertCount(1, $offers);
        self::assertSame($noted->format('Y-m-d'), $offers[0]->getStartsOn()->format('Y-m-d'));
        self::assertSame($noted->modify('+7 days')->format('Y-m-d'), $offers[0]->getEndsOn()->format('Y-m-d'));
    }

    public function testAReceiptPhotoKeptOnTheDeviceIsImportedOnceAndTheSameFileIsNotImportedTwice(): void
    {
        $this->account('photo');
        // Le catalogue invente a deja ses tickets: seuls ceux qui s'ajoutent sont comptes.
        $before = count($this->em()->getRepository(CourseReceipt::class)->findBy(['user' => $this->user('photo')]));
        $path = sys_get_temp_dir() . '/ticket-hors-ligne-' . bin2hex(random_bytes(4)) . '.txt';
        file_put_contents($path, "MAGASIN EXEMPLE\nPATES COMPLETES 500G   1,20\nLAIT 1L   0,95\nTOTAL   2,15\n");
        $send = function (string $id) use ($path): array {
            $copy = $path . '.' . $id;
            copy($path, $copy);
            $this->client->request('POST', '/courses/offline/receipt', ['id' => $id, 'at' => self::moment(-7200)], ['file' => new UploadedFile($copy, 'ticket.txt', 'text/plain', null, true)], ['HTTP_X_CSRF_TOKEN' => $this->token, 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

            return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
        };
        $first = $send('photo-1');
        self::assertResponseIsSuccessful();
        self::assertSame('applied', $first['outcome']);
        self::assertCount($before + 1, $this->em()->getRepository(CourseReceipt::class)->findBy(['user' => $this->user('photo')]));
        // Renvoyee apres une coupure (meme identifiant): meme reponse, pas de second ticket.
        $again = $send('photo-1');
        self::assertSame('applied', $again['outcome']);
        self::assertSame($first['receipt'], $again['receipt']);
        // Le meme fichier sous un autre identifiant: refuse, et dit sur l'ecran des conflits.
        $twice = $send('photo-2');
        self::assertSame('rejected', $twice['outcome']);
        self::assertStringContainsString('déjà été envoyée', $twice['message']);
        self::assertCount($before + 1, $this->em()->getRepository(CourseReceipt::class)->findBy(['user' => $this->user('photo')]));
        $crawler = $this->client->request('GET', '/courses/conflicts');
        self::assertStringContainsString('Photo de ticket prise le', $crawler->filter('[data-conflict="rejected"]')->text());
        // Sans fichier: refuse avec la raison, l'appareil garde sa photo.
        $this->client->request('POST', '/courses/offline/receipt', ['id' => 'photo-3'], [], ['HTTP_X_CSRF_TOKEN' => $this->token, 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseStatusCodeSame(422);
        self::assertNotSame('', json_decode((string) $this->client->getResponse()->getContent(), true)['error']);
        @unlink($path);
    }

    /**
     * Le compte et le profil choisis sur « Importer un ticket » partent avec la photo; devenus impossibles, le ticket
     * est pris sans eux et c'est dit.
     */
    public function testTheAccountChosenWithoutNetworkGoesWithTheReceipt(): void
    {
        [$user] = $this->account('choix');
        $manager = $this->em();
        $accounts = [];
        foreach (['ouvert' => $user, 'archive' => $user] as $name => $owner) {
            $accounts[$name] = (new \App\Entity\BankAccount())->setUser($this->user('choix'))->setEncryptedName((string) static::getContainer()->get(BankEncryptionService::class)->encrypt($name))->setType(\App\Entity\BankAccount::TYPE_CURRENT);
            $manager->persist($accounts[$name]);
        }
        $accounts['archive']->archive();
        $manager->flush();
        $send = function (string $id, string $account, string $profile) : ?CourseReceipt {
            $path = sys_get_temp_dir() . '/ticket-choix-' . bin2hex(random_bytes(4)) . '.txt';
            file_put_contents($path, "MAGASIN EXEMPLE\nPAIN $id   1,20\nTOTAL   1,20\n");
            $this->client->request('POST', '/courses/offline/receipt', ['id' => $id, 'at' => self::moment(-7200), 'bankAccount' => $account, 'profile' => $profile], ['file' => new UploadedFile($path, 'ticket.txt', 'text/plain', null, true)], ['HTTP_X_CSRF_TOKEN' => $this->token, 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
            @unlink($path);
            $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
            self::assertSame('applied', $answer['outcome'] ?? null);

            return $this->em()->getRepository(CourseReceipt::class)->findOneBy(['publicId' => $answer['receipt']]);
        };
        self::assertSame($accounts['ouvert']->getPublicId(), $send('choix-1', $accounts['ouvert']->getPublicId(), '')?->getAccount()?->getPublicId());
        self::assertCount(0, $this->client->request('GET', '/courses/conflicts')->filter('[data-conflict]'));
        self::assertNull($send('choix-2', $accounts['archive']->getPublicId(), 'inconnu')?->getAccount());
        $said = $this->client->request('GET', '/courses/conflicts')->filter('[data-conflict="rejected"]')->text();
        self::assertStringContainsString('Le compte choisi ne peut plus payer un ticket', $said);
        self::assertStringContainsString('Le profil d\'import choisi n\'existe plus', $said);
        self::assertStringContainsString('Le ticket, lui, est bien enregistré', $said);
        // La page d'envoi donne ces memes identifiants a l'appareil, pas un rang dans la liste.
        $values = $this->client->request('GET', '/courses/upload')->filter('select[name$="[account]"] option')->each(static fn ($option): string => (string) $option->attr('value'));
        self::assertContains($accounts['ouvert']->getPublicId(), $values);
    }

    // Outils.

    public function testThePriceBookKeptOnTheDevicePricesALineAddedWithoutNetworkAsTheServerWould(): void
    {
        [, $fixture] = $this->account('releve');
        $mimolette = 'g' . $fixture->types['Mimolette']->getPublicId();
        $this->client->xmlHttpRequest('GET', '/courses/shop/price-book');
        self::assertResponseIsSuccessful();
        self::assertSame('no-store', $this->client->getResponse()->headers->getCacheControlDirective('no-store') ? 'no-store' : '');
        $book = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['entries'];
        self::assertArrayHasKey($mimolette, $book);

        // La meme fiche ajoutee a une liste: le serveur chiffre la ligne avec les memes prix, magasin par magasin.
        $result = $this->replay([
            ['id' => 'b-1', 'at' => self::moment(-60), 'op' => 'list.create', 'tempId' => 'tmp-l', 'name' => 'Releve'],
            ['id' => 'b-2', 'at' => self::moment(-50), 'op' => 'add', 'list' => 'tmp-l', 'tempId' => 'tmp-i', 'key' => $mimolette, 'quantity' => 1, 'unit' => $book[$mimolette]['unit']],
        ]);
        $line = $result['lists'][$result['idMap']['tmp-l']]['items'][0];
        self::assertNotSame([], $line['prices']);
        self::assertSame(array_keys($line['prices']), array_keys($book[$mimolette]['prices']));
        foreach ($line['prices'] as $store => $price) {
            self::assertSame($price['total'], $book[$mimolette]['prices'][$store]['total']);
            self::assertSame($price['unitPrice'], $book[$mimolette]['prices'][$store]['unitPrice']);
            self::assertSame($price['articleId'], $book[$mimolette]['prices'][$store]['articleId']);
        }
        self::assertSame($line['best'], $book[$mimolette]['best']);
        // Une fiche a plusieurs articles donne aussi les prix de chacun (article choisi sans reseau).
        $several = array_filter($book, static fn (array $entry): bool => $entry['articles'] !== []);
        self::assertNotSame([], $several);
        foreach (reset($several)['articles'] as $article) {
            self::assertArrayHasKey('prices', $article);
            self::assertArrayHasKey('olds', $article);
        }
    }

    /** « Le plus recent l'emporte », a l'heure du serveur: l'appareil joint l'heure qu'il est chez lui. */
    public function testAGestureIsDatedByTheServerClockWhateverThePhoneClockSays(): void
    {
        [, $fixture] = $this->account('horloge');
        $state = $this->post('/courses/shop/add', ['key' => 'g' . $fixture->types['Mimolette']->getPublicId()]);
        [$list, $item] = [$state['list']['id'], $state['items'][0]['id']];
        // Il y a une minute, en ligne: 3.
        $this->post('/courses/shop/lists/' . $list . '/items/' . $item, ['quantity' => 3]);
        $this->em()->getConnection()->executeStatement('UPDATE course_shop_gesture SET made_at_ms = made_at_ms - 60000');

        // Un telephone qui retarde de deux minutes: son geste, fait il y a dix secondes, est bien le dernier.
        $set = fn (string $id, int $quantity, int $at, ?int $now): array => $this->replay([['id' => $id, 'at' => self::moment($at), 'op' => 'qty', 'list' => $list, 'item' => $item, 'quantity' => $quantity]], $now !== null ? self::moment($now) : null);
        $result = $set('h-1', 5, -130, -120);
        self::assertSame(['h-1'], $result['applied']);
        self::assertEquals(5, $result['lists'][$list]['items'][0]['qty']);

        // Un telephone qui avance de 4 min 40 (sous la limite de 5 min) ne bloque pas les gestes faits ensuite
        // ailleurs.
        self::assertSame(['h-2'], $set('h-2', 7, 275, 280)['applied']);
        $result = $set('h-3', 8, 0, 0);
        self::assertSame(['h-3'], $result['applied']);
        self::assertEquals(8, $result['lists'][$list]['items'][0]['qty']);

        // La regle elle-meme ne change pas: un geste plus ancien est laisse de cote, meme venu d'un telephone en
        // avance.
        self::assertSame('conflict', $set('h-4', 1, 100, 280)['rejected'][0]['reason']);
        // Une page gardee qui ne donne pas son heure: rien n'est corrige.
        self::assertSame('conflict', $set('h-5', 1, -120, null)['rejected'][0]['reason']);
    }

    /** Un catalogue garde sur l'appareil nomme encore ce que le serveur a reuni depuis. */
    public function testALineAddedForAMergedTypeOrArticleGoesToTheOneThatTookItOver(): void
    {
        [$user, $fixture] = $this->account('reunis');
        [$emmental, $mimolette] = ['g' . $fixture->types['Emmental']->getPublicId(), 'g' . $fixture->types['Mimolette']->getPublicId()];
        [$grated, $whole] = [$fixture->articles['mimolette-rapee']->getPublicId(), $fixture->articles['mimolette']->getPublicId()];
        $result = $this->replay([['id' => 'r-0', 'at' => self::moment(-90), 'op' => 'type.edit', 'target' => $emmental, 'fields' => ['name' => 'Mimolette'], 'base' => ['name' => 'Emmental']]]);
        self::assertSame(['r-0'], $result['applied']);
        $target = $this->product($user, $whole);
        $source = $this->em()->getRepository(CourseProduct::class)->findOneBy(['publicId' => $grated]);
        self::assertNotNull($source);
        self::assertNotNull($target->getUser());
        static::getContainer()->get(CourseProductManager::class)->merge($target->getUser(), $source, $target);
        $this->em()->flush();
        $this->em()->clear();

        $result = $this->replay([
            ['id' => 'r-1', 'at' => self::moment(-60), 'op' => 'list.create', 'tempId' => 'tmp-l', 'name' => 'Samedi'],
            ['id' => 'r-2', 'at' => self::moment(-50), 'op' => 'add', 'list' => 'tmp-l', 'tempId' => 'tmp-1', 'key' => $emmental, 'quantity' => 2],
            ['id' => 'r-3', 'at' => self::moment(-40), 'op' => 'add', 'list' => 'tmp-l', 'tempId' => 'tmp-2', 'key' => $emmental, 'article' => $grated, 'quantity' => 1],
        ]);
        self::assertSame(['r-1', 'r-2', 'r-3'], $result['applied']);
        $items = array_column($result['lists'][$result['idMap']['tmp-l']]['items'], null, 'id');
        self::assertSame([$mimolette, $mimolette], array_column($items, 'key'));
        self::assertNotSame([], $items[$result['idMap']['tmp-1']]['prices']);
        self::assertSame($whole, $items[$result['idMap']['tmp-2']]['article']);
        self::assertNotSame([], $items[$result['idMap']['tmp-2']]['prices']);

        // En ligne aussi (page restee ouverte), et le choix d'un article repris par un autre.
        $list = $result['idMap']['tmp-l'];
        $state = $this->post('/courses/shop/add', ['list' => $list, 'key' => $emmental, 'quantity' => 1]);
        self::assertSame([$mimolette, $mimolette], array_column($state['items'], 'key'));
        $line = $result['idMap']['tmp-1'];
        $result = $this->replay([['id' => 'r-4', 'at' => self::moment(0), 'op' => 'article', 'list' => $list, 'item' => $line, 'article' => $grated]]);
        self::assertSame(['r-4'], $result['applied']);
        self::assertSame($whole, array_column($result['lists'][$list]['items'], 'article', 'id')[$line]);

        // Un article d'un autre type: la ligne ne change pas, et la raison est dite, sans reseau comme en ligne.
        $other = $fixture->articles['lait']->getPublicId();
        $result = $this->replay([['id' => 'r-5', 'at' => self::moment(1), 'op' => 'article', 'list' => $list, 'item' => $line, 'article' => $other]]);
        self::assertSame(['r-5', 'invalid'], [$result['rejected'][0]['id'], $result['rejected'][0]['reason']]);
        self::assertStringContainsString('n\'est plus dans ce type de produit', $result['rejected'][0]['message']);
        self::assertSame($whole, array_column($result['lists'][$list]['items'], 'article', 'id')[$line]);
        self::assertStringContainsString('n\'est plus dans ce type de produit', $this->post('/courses/shop/lists/' . $list . '/items/' . $line, ['article' => $other])['error']);
        self::assertResponseStatusCodeSame(422);
    }

    /**
     * La liste a avance par les gestes de l'appareil lui-meme, dont la reponse s'est perdue: l'archiver n'est pas un
     * conflit.
     */
    public function testArchivingAListOnlyThisDeviceChangedIsNotAConflict(): void
    {
        [, $fixture] = $this->account('reponse-perdue');
        $state = $this->post('/courses/shop/add', ['key' => 'g' . $fixture->types['Mimolette']->getPublicId()]);
        // La ligne date d'avant le changement de quantite.
        $this->em()->getConnection()->executeStatement('UPDATE course_shop_gesture SET made_at_ms = made_at_ms - 60000');
        [$list, $item, $version] = [$state['list']['id'], $state['items'][0]['id'], $state['version']];
        $quantity = ['id' => 'p-1', 'at' => self::moment(-30), 'op' => 'qty', 'list' => $list, 'item' => $item, 'quantity' => 4];
        $this->replay([$quantity]);
        $seen = static fn (float $count): array => ['version' => $version, 'name' => $state['list']['name'], 'completed' => false, 'lines' => [['id' => $item, 'qty' => $count, 'unit' => $state['items'][0]['unit'], 'checked' => false, 'article' => null]]];

        // Ce que l'appareil montrait n'est pas la liste du serveur: le conflit reste.
        $result = $this->replay([$quantity, ['id' => 'p-2', 'at' => self::moment(-20), 'op' => 'list.archive', 'list' => $list, 'base' => $seen(2)]]);
        self::assertSame(['p-2'], array_column($result['conflicted'], 'id'));
        $result = $this->replay([$quantity, ['id' => 'p-3', 'at' => self::moment(-10), 'op' => 'list.archive', 'list' => $list, 'base' => $seen(4)]]);
        self::assertSame([['p-1', 'p-3'], []], [$result['applied'], $result['conflicted']]);
        $this->em()->clear();
        self::assertTrue($this->em()->getRepository(CourseShoppingList::class)->findOneBy(['publicId' => $list])?->isArchived());
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function post(string $url, array $body): array
    {
        $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->token, 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], (string) json_encode($body));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    /** @return array{0: User, 1: CatalogueFixture} un compte connecte, son catalogue, et le jeton de ses gestes */
    private function account(string $username, bool $login = true): array
    {
        $manager = $this->em();
        $user = (new User())->setUsername($username)->setPassword('test-password')->setEmail($username . '@example.test')->setEmailVerified(true);
        $manager->persist($user);
        $manager->flush();
        $container = static::getContainer();
        $fixture = new CatalogueFixture($manager, $container->get(BankEncryptionService::class), $container->get(CourseCategorySeeder::class), $container->get(CourseSubcategorySeeder::class), $user);
        if ($login) {
            $this->client->loginUser($user);
            $crawler = $this->client->request('GET', '/courses');
            $this->token = json_decode($crawler->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR)['token'];
        }

        return [$user, $fixture];
    }

    /**
     * @param list<array<string, mixed>> $actions
     * @param string|null                $now     l'heure qu'il est sur l'appareil au moment de l'envoi
     * @return array<string, mixed>
     */
    private function replay(array $actions, ?string $now = null): array
    {
        $this->client->request('POST', '/courses/shop/replay', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->token, 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], (string) json_encode(['actions' => $actions] + ($now !== null ? ['now' => $now] : [])));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function user(string $username): User
    {
        return $this->em()->getRepository(User::class)->findOneBy(['username' => $username]) ?? throw new \LogicException('Compte absent.');
    }

    /** L'article tel qu'il est enregistre maintenant. */
    private function product(User $user, string $publicId): CourseProduct
    {
        $this->em()->clear();

        return $this->em()->getRepository(CourseProduct::class)->findOneBy(['publicId' => $publicId, 'user' => $this->user($user->getUsername())]) ?? throw new \LogicException('Article absent.');
    }

    /** Un changement fait « entre-temps » sur le serveur. */
    private function change(User $user, string $publicId, callable $change): void
    {
        $change($this->product($user, $publicId), static::getContainer()->get(BankEncryptionService::class));
        $this->em()->flush();
    }

    private function secret(?string $encrypted): ?string
    {
        return $encrypted !== null ? static::getContainer()->get(BankEncryptionService::class)->decrypt($encrypted) : null;
    }

    private static function moment(int $seconds): string
    {
        return gmdate('Y-m-d\TH:i:s', time() + $seconds) . '.000Z';
    }
}
