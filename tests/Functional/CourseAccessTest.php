<?php

namespace App\Tests\Functional;

use App\Entity\BankCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Deux garde-fous transversaux, lus dans la liste des adresses de l'application pour qu'une page ajoutee plus tard y
 * entre d'elle-meme:
 *  - aucune page des Courses, du compte ou de l'administration ne s'ouvre sans connexion;
 *  - un compte ne voit jamais un ticket, un magasin, un produit, une famille, une liste ou une fiche d'un autre compte,
 *    par aucune des pages qui prennent un identifiant.
 *
 * Tout est invente.
 */
final class CourseAccessTest extends WebTestCase
{
    private const ULID = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private BankEncryptionService $encryption;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->encryption = static::getContainer()->get(BankEncryptionService::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testNoPageOfCoursesAccountOrAdministrationOpensWithoutSigningIn(): void
    {
        $checked = 0;
        foreach ($this->routes() as $name => [$path, $methods, $requirements]) {
            // Chaque place d'adresse recoit une valeur que la page accepte: un nombre la ou un nombre est attendu.
            $url = preg_replace_callback('/\{([^}]+)\}/', static function (array $m) use ($requirements): string {
                $rule = (string) ($requirements[$m[1]] ?? '');

                foreach ([self::ULID, 'g' . self::ULID, '1', 'accept', '3250390000105'] as $candidate) {
                    if ($rule === '' || preg_match('#^(?:' . $rule . ')$#', $candidate) === 1) {
                        return $candidate;
                    }
                }

                return self::ULID;
            }, $path) ?? $path;
            $method = $methods[0] ?? 'GET';
            $this->client->request($method, $url);
            $response = $this->client->getResponse();
            self::assertTrue($response->isRedirect(), sprintf('%s %s (%s) répond %d sans connexion.', $method, $url, $name, $response->getStatusCode()));
            self::assertStringContainsString('/login', (string) $response->headers->get('Location'), sprintf('%s %s (%s) ne renvoie pas vers la connexion.', $method, $url, $name));
            ++$checked;
        }
        // La liste vient du routeur: si elle se vidait (prefixe change), ce test ne prouverait plus rien.
        self::assertGreaterThan(80, $checked);
    }

    public function testAnAccountNeverSeesWhatBelongsToAnother(): void
    {
        $owner = $this->user('proprietaire');
        $visitor = $this->user('visiteur');
        $family = static::getContainer()->get(CourseCategoryRepository::class)->findOneBy(['user' => $owner]);
        self::assertNotNull($family);
        $store = (new CourseStore())->setUser($owner)->setEncryptedName($this->encryption->encrypt('Magasin Secret') ?? '')->setChain('Secret')->setCountry('FR');
        $group = (new CourseProductGroup())->setUser($owner)->setEncryptedName($this->encryption->encrypt('Nom usuel secret') ?? '');
        $product = (new CourseProduct())->setUser($owner)->setEncryptedName($this->encryption->encrypt('PRODUIT SECRET') ?? '')->setCategory($family)->setDefaultUnit(CourseProduct::UNIT_PIECE)->setGroup($group)->setBarcode('3250390000105');
        $receipt = (new CourseReceipt())->setUser($owner)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime('-3 days'))->setTotalAmount(4.20);
        $receipt->addLine((new CourseReceiptLine())->setUser($owner)->setEncryptedRawLabel($this->encryption->encrypt('PRODUIT SECRET') ?? '')->setProduct($product)->setCategory($family)->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice(4.20)->setLineTotal(4.20)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH)->setBarcode('3250390000105'));
        $receipt->markConfirmed();
        $list = (new CourseShoppingList())->setUser($owner)->setName('Liste secrète');
        $list->addItem((new CourseShoppingListItem())->setGroup($group)->setDesiredQuantity(1)->setUnit('piece'));
        foreach ([$store, $group, $product, $receipt, $list] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        // Chaque identifiant du proprietaire est essaye a chaque place ou une page en attend un.
        $ids = [
            'ticket' => $receipt->getPublicId(),
            'magasin' => $store->getPublicId(),
            'produit' => $product->getPublicId(),
            'famille' => $family->getPublicId(),
            'liste' => $list->getPublicId(),
            'nom usuel' => $group->getPublicId(),
            'fiche du nom usuel' => 'g' . $group->getPublicId(),
            'fiche du produit' => 'p' . $product->getPublicId(),
        ];
        $this->client->loginUser($visitor);
        $checked = 0;
        foreach ($this->routes() as $name => [$path, $methods]) {
            if (!in_array('GET', $methods, true) || !str_starts_with($path, '/courses') || preg_match('/\{(publicId|key|receiptPublicId)\}/', $path) !== 1) {
                continue;
            }
            foreach ($ids as $what => $id) {
                $url = str_replace(['{publicId}', '{key}', '{receiptPublicId}', '{page}'], [$id, $id, $receipt->getPublicId(), '1'], $path);
                $this->client->request('GET', $url);
                $status = $this->client->getResponse()->getStatusCode();
                self::assertContains($status, [403, 404], sprintf('GET %s (%s) avec le %s d\'un autre compte répond %d.', $url, $name, $what, $status));
                ++$checked;
            }
        }
        self::assertGreaterThan(100, $checked);

        // Le code-barres d'un produit d'un autre compte: inconnu, comme s'il n'existait pas.
        $this->client->request('GET', '/courses/barcode/3250390000105', [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame([null, []], [$answer['product'], $answer['candidates']]);
        // Et aucune page de liste du visiteur ne cite ce qui est au proprietaire.
        foreach (['/courses', '/courses/receipts', '/courses/stores', '/courses/products', '/courses/shopping-lists', '/courses/expenses'] as $url) {
            $this->client->request('GET', $url);
            if ($this->client->getResponse()->getStatusCode() === 404) {
                continue;
            }
            self::assertResponseIsSuccessful($url);
            foreach (['Magasin Secret', 'PRODUIT SECRET', 'Nom usuel secret', 'Liste secrète'] as $hidden) {
                self::assertStringNotContainsString($hidden, (string) $this->client->getResponse()->getContent(), $url);
            }
        }
    }

    /**
     * @return array<string, array{0: string, 1: list<string>, 2: array<string, string>}> adresses des Courses, du compte et de l'administration, avec ce que chaque place d'adresse accepte
     */
    private function routes(): array
    {
        $routes = [];
        foreach (static::getContainer()->get(RouterInterface::class)->getRouteCollection() as $name => $route) {
            if (preg_match('#^/(courses|account|admin)(/|$)#', $route->getPath()) === 1) {
                $routes[$name] = [$route->getPath(), $route->getMethods() ?: ['GET'], $route->getRequirements()];
            }
        }

        return $routes;
    }

    private function user(string $username): User
    {
        $user = (new User())->setUsername($username)->setPassword('test-password')->setEmail($username . '@example.test')->setEmailVerified(true);
        $this->entityManager->persist($user);
        $this->entityManager->persist((new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE));
        $this->entityManager->flush();
        static::getContainer()->get(CourseCategorySeeder::class)->ensureForUser($user);

        return $user;
    }
}
