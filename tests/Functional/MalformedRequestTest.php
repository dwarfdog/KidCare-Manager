<?php

namespace App\Tests\Functional;

use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Service\RequestText;
use App\Tests\Support\ReceiptReviewFixture;
use App\Tests\Support\SwitchableCsrfTokenManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Demandes fabriquees a la main: un tableau a la place d'un texte vaut un champ vide, un texte qui n'est pas en UTF-8 est
 * refuse. Aucune ne fait une erreur du serveur. Tout est invente.
 */
final class MalformedRequestTest extends WebTestCase
{
    private KernelBrowser $client;
    private ReceiptReviewFixture $fixture;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        SwitchableCsrfTokenManager::$valid = true;
        static::getContainer()->set('security.csrf.token_manager', new SwitchableCsrfTokenManager());
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $user = (new User())->setUsername('tableaux')->setPassword('test-password')->setEmail('tableaux@example.test')->setEmailVerified(true);
        $manager->persist($user);
        $manager->flush();
        $this->fixture = new ReceiptReviewFixture($manager, static::getContainer()->get(BankEncryptionService::class), static::getContainer()->get(CourseCategorySeeder::class), $user);
        $this->fixture->fill(5, 4);
        $manager->flush();
        $this->client->loginUser($user);
    }

    public function testAnArrayInPlaceOfATextNeverStopsThePage(): void
    {
        $receipt = '/courses/receipts/' . $this->fixture->pending->getPublicId();
        $article = $this->fixture->article('RIZ LONG', $this->fixture->category('Épicerie salée'));
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $array = ['x', ['y' => 'z']];
        $line = array_fill_keys(['rawLabel', 'kind', 'product', 'category', 'newProductName', 'quantity', 'unit', 'unitPrice', 'lineTotal', 'discount', 'barcode', 'contentQuantity', 'contentUnit', 'open', 'box'], $array);
        $forms = [
            '/courses/offers' => array_fill_keys(['product', 'store', 'unitPrice', 'unit', 'startsOn', 'endsOn', 'note'], $array),
            '/courses/journal/decide' => ['action' => 'accept', 'ids' => [$array]],
            '/courses/complete' => ['rows' => [$article->getPublicId() => array_fill_keys(['unitCount', 'unitQuantity', 'contentUnit', 'count', 'quantity', 'unit'], $array)]],
            '/care/presets/batch' => ['new' => [array_fill_keys(['start_time', 'end_time', 'meals', 'label', 'nanny'], $array)]],
            $receipt . '/review' => ['lines' => [$line], 'payments' => [array_fill_keys(['kind', 'amount', 'account', 'operation'], $array)]],
            $receipt . '/format' => ['format' => array_fill_keys(['name', 'detectText', 'country', 'start', 'end', 'totalWord', 'label', 'detail', 'before', 'after'], $array)],
            '/bank/transactions/batch' => ['ids' => [$array], 'batch_action' => 'verify'],
            '/courses/products/classify' => ['category' => [$article->getPublicId() => $array]],
        ];
        $this->client->catchExceptions(false);
        foreach ($forms as $url => $fields) {
            $this->client->request('POST', $url, ['_token' => 'x'] + $fields);
            self::assertLessThan(500, $this->client->getResponse()->getStatusCode(), $url);
        }
        $json = [
            '/courses/products/' . $article->getPublicId() . '/size-set' => ['quantity' => 2, 'unit' => $array],
            '/courses/products/' . $article->getPublicId() . '/barcode-set' => ['barcode' => $array],
            '/courses/shop/add' => ['list' => $array, 'name' => $array],
        ];
        foreach ($json as $url => $fields) {
            $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'x', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], (string) json_encode($fields + ['_token' => 'x']));
            self::assertLessThan(500, $this->client->getResponse()->getStatusCode(), $url);
        }
        $this->client->request('GET', $receipt . '/line-insight', ['product' => $article->getPublicId(), 'label' => $array, 'unit' => $array]);
        self::assertLessThan(500, $this->client->getResponse()->getStatusCode());
    }

    /** Une page dont le modele lit lui-meme l'adresse ou un temoin repond aussi. */
    public function testAnArrayInTheAddressOrACookieNeverStopsThePage(): void
    {
        foreach (['/bank/import?account[]=x', '/bank/transactions/new?account[]=x&from[]=x&date[]=x', '/bank/transactions/new?account[a][b]=x'] as $url) {
            $this->client->request('GET', $url);
            self::assertLessThan(500, $this->client->getResponse()->getStatusCode(), $url);
        }
        $this->client->disableReboot();
        static::getContainer()->get('event_dispatcher')->addListener('kernel.request', static fn (RequestEvent $event) => $event->getRequest()->cookies->set('nav_closed', ['x']), 4096);
        $this->client->request('GET', '/bank/import');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    public function testATextThatIsNotUtf8IsRefused(): void
    {
        foreach (['name' => "Caf\xE9", "na\xE9me" => 'x'] as $field => $value) {
            $this->client->request('POST', '/courses/import-profiles/new', ['course_import_profile' => [$field => $value]]);
            self::assertResponseStatusCodeSame(400);
        }
        $this->client->request('GET', '/courses/products', ['q' => "Caf\xE9"]);
        self::assertResponseStatusCodeSame(400);
        $this->client->request('GET', '/courses/products', ['q' => 'Café']);
        self::assertResponseIsSuccessful();
    }

    public function testOnlyAPlainValueIsReadAsText(): void
    {
        self::assertSame(['a', '3', 'x', ''], [RequestText::of('a'), RequestText::of(3), RequestText::of(['a'], 'x'), RequestText::of(null)]);
        self::assertSame(['k' => 'a', 2 => '5'], RequestText::all(['k' => 'a', 1 => ['b'], 2 => 5, 3 => null]));
        self::assertSame([], RequestText::all('a'));
    }
}
