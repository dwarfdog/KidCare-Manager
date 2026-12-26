<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankImportBatch;
use App\Entity\BankTransaction;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptPayment;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Model\BankIncomingLine;
use App\Service\BankEncryptionService;
use App\Service\BankIncomingChoiceException;
use App\Service\BankIncomingService;
use App\Service\BankIncomingStore;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Rapprochement d'un releve: plusieurs operations de meme montant, l'enseigne avant la date, et les propositions
 * refaites d'apres les choix faits a la main. Enseignes, libelles et montants inventes.
 */
final class BankStatementMatchingTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private User $user;
    private BankAccount $account;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->manager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $this->user = (new User())->setUsername('releve')->setPassword('test-password')->setEmail('releve@example.test')->setEmailVerified(true);
        $this->account = (new BankAccount())->setUser($this->user)->setEncryptedName($this->secret('Compte courant'))->setType(BankAccount::TYPE_CURRENT)->setInitialBalanceDate(new \DateTime('2026-01-01'));
        $this->manager->persist($this->user);
        $this->manager->persist($this->account);
        $this->manager->flush();
    }

    /**
     * Deux tickets du meme montant dans deux enseignes: chaque ligne va a l'operation de l'enseigne qu'elle nomme, meme
     * si l'autre est plus proche en date.
     *
     * @dataProvider orders
     */
    public function testTheShopNamedByTheLineComesBeforeTheClosestDate(bool $reversed): void
    {
        $east = $this->operation('2026-11-05', 'Courses - Est', 'E.Leclerc');
        $west = $this->operation('2026-11-07', 'Courses - Ouest', 'Lidl');
        $lines = [$this->line('2026-11-08', 'CB LECLERC EST 0511'), $this->line('2026-11-09', 'CB LIDL 4512')];
        $lines = $reversed ? array_reverse($lines) : $lines;
        self::assertSame(['CB LECLERC EST 0511' => $east, 'CB LIDL 4512' => $west], $this->proposals($lines));
        $this->incoming()->apply($this->user, $this->account, $lines, [], 'releve.csv');
        $this->manager->flush();
        self::assertSame(2, $this->stored(BankTransaction::class));
        self::assertSame(['2026-11-08', '2026-11-09'], [$east->getDate()->format('Y-m-d'), $west->getDate()->format('Y-m-d')]);
    }

    /**
     * Operations saisies dans la Banque, sans ticket: leur libelle joue le meme role, puis la date. La ligne qui n'a
     * qu'une operation possible la recoit, quel que soit l'ordre du fichier.
     *
     * @dataProvider orders
     */
    public function testAnOperationWithoutReceiptFollowsTheSameRule(bool $reversed): void
    {
        $power = $this->operation('2026-11-06', 'Energie Exemple');
        $other = $this->operation('2026-11-08', 'Coiffeur');
        $lines = [$this->line('2026-11-08', 'PRLV ENERGIE EXEMPLE'), $this->line('2026-11-09', 'CB SALON')];
        self::assertSame(['CB SALON' => $other, 'PRLV ENERGIE EXEMPLE' => $power], $this->proposals($reversed ? array_reverse($lines) : $lines));

        $lines = [$this->line('2026-11-07', 'CB UN'), $this->line('2026-11-03', 'CB DEUX')];
        self::assertSame(['CB DEUX' => $power, 'CB UN' => $other], $this->proposals($reversed ? array_reverse($lines) : $lines));
    }

    /** @return iterable<string, array{bool}> */
    public static function orders(): iterable
    {
        yield 'ordre du fichier' => [false];
        yield 'ordre inverse' => [true];
    }

    /** Chaque ligne liste toutes les operations possibles; un choix fait a la main refait les autres propositions. */
    public function testEveryPossibleOperationIsListedAndTheOthersFollowAChoice(): void
    {
        $first = $this->operation('2026-11-06', 'Achat un');
        $second = $this->operation('2026-11-07', 'Achat deux');
        $lines = [$this->line('2026-11-06', 'CB A'), $this->line('2026-11-07', 'CB B')];
        foreach ($this->incoming()->plan($this->user, $this->account, $lines) as $row) {
            self::assertCount(2, $row['options']);
        }
        self::assertSame(['CB A' => $first, 'CB B' => $second], $this->proposals($lines));
        self::assertSame(['CB A' => $second, 'CB B' => $first], $this->proposals($lines, [0 => ['action' => 'match', 'operation' => $second->getPublicId()]]));
        // Une ligne ignoree ou a creer laisse son operation a une autre.
        self::assertSame(['CB A' => null, 'CB B' => $second], $this->proposals($lines, [0 => ['action' => 'create']]));
        self::assertSame(['CB A' => $first, 'CB B' => null], $this->proposals($lines, [1 => ['action' => 'ignore']]));

        $this->incoming()->apply($this->user, $this->account, $lines, [0 => ['action' => 'match', 'operation' => $second->getPublicId()]], 'releve.csv');
        $this->manager->flush();
        self::assertSame(2, $this->stored(BankTransaction::class));
        self::assertSame(['2026-11-07', '2026-11-06'], [$first->getDate()->format('Y-m-d'), $second->getDate()->format('Y-m-d')]);
    }

    /** La meme operation pour deux lignes, ou une operation disparue: rien n'est integre, et la raison est dite. */
    public function testAnOperationIsNeverTakenTwice(): void
    {
        $first = $this->operation('2026-11-06', 'Achat un');
        $this->operation('2026-11-07', 'Achat deux');
        $lines = [$this->line('2026-11-06', 'CB A'), $this->line('2026-11-07', 'CB B')];
        $twice = ['action' => 'match', 'operation' => $first->getPublicId()];
        foreach (['deux lignes du relevé' => [$twice, $twice], 'n\'existe plus' => [$twice, ['action' => 'match', 'operation' => 'inconnue']]] as $reason => $choices) {
            try {
                $this->incoming()->apply($this->user, $this->account, $lines, $choices, 'releve.csv');
                self::fail('Le relevé ne doit pas être intégré.');
            } catch (BankIncomingChoiceException $exception) {
                self::assertStringContainsString($reason, $exception->getMessage());
            }
        }
        $this->manager->flush();
        self::assertSame([2, 0], [$this->stored(BankTransaction::class), $this->stored(BankImportBatch::class)]);
        self::assertNull($first->getImportHash());
    }

    /** L'apercu montre les operations possibles, refait les propositions sans rien ecrire, puis integre le choix. */
    public function testThePreviewListsReviewsThenAppliesTheChoice(): void
    {
        $first = $this->operation('2026-11-06', 'Achat un');
        $second = $this->operation('2026-11-07', 'Achat deux');
        $token = static::getContainer()->get(BankIncomingStore::class)->put($this->user, [$this->line('2026-11-06', 'CB A'), $this->line('2026-11-07', 'CB B')], ['kind' => 'sync', 'account' => $this->account->getPublicId(), 'origin' => 'Essai']);
        $this->client->loginUser($this->user);
        $page = $this->client->request('GET', '/bank/incoming/' . $token);
        self::assertResponseIsSuccessful();
        self::assertCount(2, $page->filter('select[name="operation[0]"] option'));
        self::assertSame($first->getPublicId(), $page->filter('select[name="operation[0]"] option[selected]')->attr('value'));
        self::assertStringContainsString('Achat deux, du 07/11/2026 (réalisée) — donnée à une autre ligne', $page->filter('select[name="operation[0]"]')->text());
        $csrf = $page->filter('input[name="step"][value="apply"]')->closest('form')->filter('input[name="_token"]')->attr('value');

        $page = $this->client->request('POST', '/bank/incoming/' . $token, ['_token' => $csrf, 'step' => 'review', 'chosen' => json_encode([0 => ['action' => 'match', 'operation' => $second->getPublicId()]])]);
        self::assertResponseIsSuccessful();
        self::assertSame($first->getPublicId(), $page->filter('select[name="operation[1]"] option[selected]')->attr('value'));
        self::assertSame(0, $this->stored(BankImportBatch::class));

        $page = $this->client->request('POST', '/bank/incoming/' . $token, ['_token' => $csrf, 'step' => 'apply', 'action' => ['match', 'match'], 'operation' => [$first->getPublicId(), $first->getPublicId()]]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('deux lignes du relevé sont rapprochées de la même opération', (string) json_encode(json_decode((string) $page->filter('#flash-messages')->attr('data-flashes'), true), \JSON_UNESCAPED_UNICODE));
        self::assertCount(2, $page->filter('select[name^="action["]'));

        $this->client->request('POST', '/bank/incoming/' . $token, ['_token' => $csrf, 'step' => 'apply', 'action' => ['match', 'match'], 'operation' => [$second->getPublicId(), $first->getPublicId()]]);
        self::assertResponseRedirects('/bank/accounts/' . $this->account->getPublicId());
        self::assertSame(['2026-11-06' => 'Achat deux', '2026-11-07' => 'Achat un'], $this->dates());
    }

    /**
     * @param list<BankIncomingLine>                                      $lines
     * @param array<int, array{action?: string, operation?: string}> $choices
     *
     * @return array<string, ?BankTransaction>
     */
    private function proposals(array $lines, array $choices = []): array
    {
        $found = [];
        foreach ($this->incoming()->plan($this->user, $this->account, $lines, $choices) as $row) {
            $found[$row['line']->label] = $row['action'] === 'match' ? $row['candidate'] : null;
        }
        ksort($found);

        return $found;
    }

    private function operation(string $date, string $label, ?string $chain = null): BankTransaction
    {
        $operation = (new BankTransaction())->setUser($this->user)->setAccount($this->account)->setDate(new \DateTime($date))->setEncryptedLabel($this->secret($label))->setSignedAmount(20, BankTransaction::TYPE_EXPENSE);
        $this->manager->persist($operation);
        if ($chain !== null) {
            $operation->setSource(BankTransaction::SOURCE_COURSES);
            $store = (new CourseStore())->setUser($this->user)->setEncryptedName($this->secret('Magasin ' . $label))->setChain($chain)->setCountry('FR');
            $receipt = (new CourseReceipt())->setUser($this->user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime($date))->setTotalAmount(20)
                ->addPayment((new CourseReceiptPayment())->setUser($this->user)->setKind('card')->setAmount(20)->setAccount($this->account)->setBankTransaction($operation));
            $receipt->markConfirmed();
            $this->manager->persist($store);
            $this->manager->persist($receipt);
        }
        $this->manager->flush();

        return $operation;
    }

    private function line(string $date, string $label): BankIncomingLine
    {
        return new BankIncomingLine(new \DateTimeImmutable($date), -20.0, $label);
    }

    private function incoming(): BankIncomingService
    {
        return static::getContainer()->get(BankIncomingService::class);
    }

    /** @param class-string $class */
    private function stored(string $class): int
    {
        return $this->manager->getRepository($class)->count([]);
    }

    /** @return array<string, string> */
    private function dates(): array
    {
        $dates = [];
        foreach ($this->manager->getRepository(BankTransaction::class)->findBy([], ['date' => 'ASC']) as $operation) {
            $dates[$operation->getDate()->format('Y-m-d')] = static::getContainer()->get(BankEncryptionService::class)->decrypt($operation->getEncryptedLabel());
        }

        return $dates;
    }

    private function secret(string $text): string
    {
        return (string) static::getContainer()->get(BankEncryptionService::class)->encrypt($text);
    }
}
