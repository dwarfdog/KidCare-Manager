<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankAnticipatedCharge;
use App\Entity\BankAsset;
use App\Entity\BankBudget;
use App\Entity\BankCategory;
use App\Entity\BankGoal;
use App\Entity\BankHouseholdMember;
use App\Entity\BankRecurringRule;
use App\Entity\BankTransaction;
use App\Entity\CareSlotPreset;
use App\Entity\CareTemplate;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\MonthlyPayment;
use App\Entity\MonthlyPaymentAdjustment;
use App\Entity\Nanny;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Service\NannyManager;
use App\Tests\Support\ShopListFixture;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Un formulaire renvoye avec l'identifiant public d'un autre compte (liste, case ou champ cache): cet identifiant
 * n'apparait nulle part dans la page rendue. Les formulaires et leurs champs sont lus dans les pages elles-memes.
 *
 * Tout est invente.
 */
final class ForeignIdentifierRedisplayTest extends WebTestCase
{
    private const ID = '/[0-9A-HJKMNP-TV-Z]{26}/';
    /** Actions qui peuvent appeler un service exterieur, ou qui n'ont rien a reafficher. */
    private const LEFT_OUT = '~/(research|enrich|public-prices|recognize-lines|recognize-line|ai-read|read-now|logos?|sync|picture|ranger-tout|plan|second-step|logout|delete|archive|ask)(/|$)~';

    private KernelBrowser $client;
    private Connection $connection;

    /** @var array<string, string> identifiant du premier compte => celui du second, meme table */
    private array $foreign = [];

    /** @var array<string, string> */
    private array $own = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $manager->getConnection();
        $metadata = $manager->getMetadataFactory()->getAllMetadata();
        $schema = new SchemaTool($manager);
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
        $first = $this->account('premier');
        $before = $this->identifiers();
        $this->account('second');
        foreach ($this->identifiers() as $table => $ids) {
            $others = array_values(array_diff($ids, $before[$table] ?? []));
            foreach ($before[$table] ?? [] as $id) {
                $this->foreign[$id] = $others[0] ?? self::fail($table . ' est vide pour le second compte.');
            }
        }
        $this->client->loginUser($first);
    }

    public function testAForeignIdentifierNeverComesBackInThePage(): void
    {
        $seen = [];
        $shown = 0;
        foreach ($this->pages() as $url) {
            $page = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            foreach ($this->forms($page) as [$action, $pairs, $names]) {
                $signature = preg_replace(self::ID, '{id}', $action . ' ' . implode(' ', $names));
                if (isset($seen[$signature])) {
                    continue;
                }
                $seen[$signature] = true;
                foreach ([[false, true], [false, false], [true, true]] as [$keys, $unreadable]) {
                    $sent = $foreign = [];
                    foreach ($pairs as [$name, $value, $amount]) {
                        $value = $amount && $unreadable ? 'douze' : $this->swap($value, $foreign);
                        $sent[] = rawurlencode($keys ? $this->swap($name, $foreign) : $name) . '=' . rawurlencode($value);
                    }
                    parse_str(implode('&', $sent), $values);
                    $this->client->request('POST', $action, $values);
                    $status = $this->client->getResponse()->getStatusCode();
                    self::assertLessThan(500, $status, $signature);
                    $shown += $status < 300 || $status === 422 ? 1 : 0;
                    if ($this->client->getResponse()->isRedirection()) {
                        $this->client->followRedirect();
                    }
                    $content = (string) $this->client->getResponse()->getContent();
                    foreach (array_unique($foreign) as $id) {
                        self::assertStringNotContainsString($id, $content, 'Identifiant d\'un autre compte rendu par ' . $signature . ' (page ' . $url . ')');
                    }
                }
            }
        }
        $fields = implode("\n", array_keys($seen));
        if (getenv('FORMS_OUTPUT')) {
            file_put_contents((string) getenv('FORMS_OUTPUT'), $fields);
        }
        // Les formulaires qui reaffichent une saisie, chacun avec ses champs d'identifiant.
        foreach (self::WANTED as $wanted) {
            self::assertMatchesRegularExpression('~^' . $wanted . '~m', $fields);
        }
        self::assertGreaterThan(30, $shown, 'Pages rendues sans redirection.');
    }

    /** Adresse et champs d'identifiant attendus parmi les formulaires essayes. */
    private const WANTED = [
        '/bank/transactions/batch category member ids', '/bank/transactions/new bank_transaction\[memberToken\]', '/bank/transactions/\{id\}/edit bank_transaction\[memberToken\]',
        '/bank/transactions/\{id\}/split lines\[0\]\[category\]', '/bank/transactions/categorize categories', '/bank/category-rules category account', '/bank/budgets/suggested selected\[\] amounts',
        '/bank/savings/convert\?category=\{id\} ids\[\] target', '/bank/alerts/save target_public_id', '/bank/net-worth asset', '/bank/household/members member', '/bank/loans/terms loans',
        '/bank/balance-check account', '/bank/import account', '/monthly-payment/\{id\}/installments bank_account bank_category', '/care/presets/batch rows', '/care-template/apply-batch templates',
        '/nanny/\{id\}/settings default_child payment_account', '/courses/products/new course_product\[category\]', '/courses/complete\?page=1 rows',
        '/courses/receipts/\{id\}/review store lines\[0\]\[product\] lines\[0\]\[category\] payments\[0\]\[account\]', '/courses/upload course_receipt_upload\[account\]',
        '/courses/offers product store', '/courses/settings/budget counted', '/courses/price-survey/file list stores',
    ];

    /** @return list<string> */
    private function pages(): array
    {
        $id = $this->own;

        return [
            '/bank/transactions?range=all', '/bank/transactions/new', '/bank/transactions/' . $id['operation'] . '/edit', '/bank/transactions/' . $id['operation'] . '/split', '/bank/transactions/categorize',
            '/bank/transfers/new', '/bank/accounts/new?type=loan', '/bank/accounts/' . $id['loan'] . '/edit', '/bank/recurring', '/bank/anticipated-charges', '/bank/categories',
            '/bank/categories/' . $id['category'] . '/edit', '/bank/category-rules', '/bank/budgets', '/bank/goals', '/bank/savings/convert?category=' . $id['category'], '/bank/alerts',
            '/bank/net-worth', '/bank/household', '/bank/forecast', '/bank/loans', '/bank/loans/' . $id['loan'], '/bank/loans/terms', '/bank/balance-check', '/bank/import',
            '/monthly-payment/show/' . $id['payment'], '/care-template', '/care-template?tab=vignettes', '/care-template/new', '/care-template/' . $id['template'] . '/edit',
            '/nanny/' . $id['nanny'], '/nanny/' . $id['nanny'] . '/edit', '/nanny/' . $id['nanny'] . '/rate/new',
            '/courses/products/new', '/courses/products/' . $id['product'] . '/edit', '/courses/products/classify', '/courses/complete', '/courses/complete/prices', '/courses/complete/deposits',
            '/courses/categories/new', '/courses/categories/' . $id['family'] . '/edit', '/courses/categories', '/courses/stores/new', '/courses/stores/' . $id['store'] . '/edit', '/courses/stores',
            '/courses/receipts/' . $id['receipt'] . '/review', '/courses/receipts/' . $id['receipt'] . '/format', '/courses/upload', '/courses/offers', '/courses/settings',
            '/courses/shopping-lists', '/courses/shopping-lists/new', '/courses/price-survey', '/courses/import-profiles/new',
        ];
    }

    /**
     * Formulaires POST de la page qui portent un identifiant: adresse, [nom, valeur, montant ?], noms de ces champs. Une
     * liste prend sa premiere valeur qui est un identifiant; une case est cochee.
     *
     * @return list<array{string, list<array{string, string, bool}>, list<string>}>
     */
    private function forms(Crawler $page): array
    {
        $forms = [];
        foreach ($page->filter('main form') as $node) {
            $form = new Crawler($node, $page->getUri());
            $action = (string) parse_url((string) ($form->attr('action') ?: $page->getUri()), PHP_URL_PATH);
            $query = parse_url((string) ($form->attr('action') ?: $page->getUri()), PHP_URL_QUERY);
            if (strtolower((string) $form->attr('method')) !== 'post' || preg_match(self::LEFT_OUT, $action) === 1) {
                continue;
            }
            $pairs = $names = [];
            $id = $form->attr('id');
            $outside = $id !== null && $id !== '' ? iterator_to_array($page->filter('[form="' . $id . '"]')) : [];
            foreach ([...$form->filter('input[name], select[name], textarea[name]'), ...$outside] as $field) {
                \assert($field instanceof \DOMElement);
                $name = $field->getAttribute('name');
                $type = $field->nodeName === 'input' ? $field->getAttribute('type') : $field->nodeName;
                $value = $field->nodeName === 'textarea' ? $field->textContent : $field->getAttribute('value');
                if ($name === '' || in_array($type, ['file', 'submit', 'button'], true)) {
                    continue;
                }
                if ($type === 'select') {
                    $options = (new Crawler($field))->filter('option')->each(static fn (Crawler $option): string => (string) $option->attr('value'));
                    $value = array_values(preg_grep(self::ID, $options) ?: [])[0] ?? $options[0] ?? '';
                } elseif ($type === 'hidden' && preg_match('/\[?(product|article|store|category)\]?$/', $name) === 1 && $value === '') {
                    // Champ rempli par la fenetre de recherche de la page.
                    $value = $this->own['product'];
                }
                if (preg_match(self::ID, $name . ' ' . $value) === 1 && $name !== '_token' && !str_ends_with($name, '[_token]')) {
                    $names[] = $name;
                }
                $pairs[] = [$name, $value, $field->hasAttribute('inputmode') && $type !== 'hidden'];
            }
            if ($names !== []) {
                $forms[] = [$action . ($query ? '?' . $query : ''), $pairs, array_values(array_unique($names))];
            }
        }

        return $forms;
    }

    /** @param list<string> $foreign identifiants mis a la place de ceux du compte */
    private function swap(string $text, array &$foreign): string
    {
        return (string) preg_replace_callback(self::ID, function (array $match) use (&$foreign): string {
            return isset($this->foreign[$match[0]]) ? $foreign[] = $this->foreign[$match[0]] : $match[0];
        }, $text);
    }

    /** @return array<string, list<string>> */
    private function identifiers(): array
    {
        $all = [];
        foreach ($this->connection->fetchFirstColumn("SELECT m.name FROM sqlite_master m JOIN pragma_table_info(m.name) c WHERE m.type = 'table' AND c.name = 'public_id'") as $table) {
            $all[(string) $table] = array_map('strval', $this->connection->fetchFirstColumn('SELECT public_id FROM "' . $table . '" WHERE public_id IS NOT NULL ORDER BY id'));
        }

        return $all;
    }

    private function account(string $name): User
    {
        $container = static::getContainer();
        $manager = $container->get(EntityManagerInterface::class);
        $encrypt = static fn (string $text): string => (string) $container->get(BankEncryptionService::class)->encrypt($text);
        $user = (new User())->setUsername($name)->setEmail($name . '@example.test')->setPassword('hash')->setEmailVerified(true);
        $manager->persist($user);
        $manager->flush();
        $courses = new ShopListFixture($manager, $container->get(BankEncryptionService::class), $container->get(CourseCategorySeeder::class), $user);

        $current = (new BankAccount())->setUser($user)->setEncryptedName($encrypt('Compte'))->setType(BankAccount::TYPE_CURRENT);
        $savings = (new BankAccount())->setUser($user)->setEncryptedName($encrypt('Livret'))->setType(BankAccount::TYPE_SAVINGS);
        $loan = (new BankAccount())->setUser($user)->setEncryptedName($encrypt('Pret'))->setType(BankAccount::TYPE_LOAN)
            ->setLoanInitialCapital(1000)->setLoanReferenceCapital(800)->setLoanReferenceDate(new \DateTimeImmutable('today'))->setLoanMonthlyPayment(100)->setLoanPaymentDay(5)->setLoanDebitAccount($current);
        $category = (new BankCategory())->setUser($user)->setName('Loisirs')->setType(BankCategory::TYPE_EXPENSE);
        $other = (new BankCategory())->setUser($user)->setName('Vacances')->setType(BankCategory::TYPE_EXPENSE);
        $member = (new BankHouseholdMember())->setUser($user)->setName('Personne');
        $rule = (new BankRecurringRule())->setUser($user)->setAccount($current)->setCategory($category)->setEncryptedLabel($encrypt('Abonnement'))
            ->setSignedAmount(-20)->setFrequency(BankRecurringRule::FREQUENCY_MONTHLY)->setStartDate(new \DateTime('-6 months'))->setActive(true);
        $charge = (new BankAnticipatedCharge())->setUser($user)->setAccount($current)->setCategory($category)->setEncryptedLabel($encrypt('Cotisation'))
            ->setAmount(60)->setFrequency(BankAnticipatedCharge::FREQUENCY_MONTHLY)->setStartDate(new \DateTime('-1 year'));
        $entities = [$current, $savings, $loan, $category, $other, $member, $rule, $charge,
            (new BankAsset())->setUser($user)->setName('Velo')->setType(BankAsset::TYPE_ASSET)->setCurrentValue(100),
            (new BankBudget())->setUser($user)->setCategory($category)->setPeriodType(BankBudget::PERIOD_MONTH)->setAmount(100),
            (new BankGoal())->setUser($user)->setName('Voyage')->setTargetAmount(1000)->setCurrentAmount(100)];
        $operations = [];
        for ($index = 0; $index < 8; ++$index) {
            $entities[] = $operations[] = (new BankTransaction())->setUser($user)->setAccount($current)->setCategory([$category, $other, null][$index % 3])->setDate(new \DateTimeImmutable('-' . (3 + 20 * $index) . ' days'))
                ->setEncryptedLabel($encrypt('Essai ' . $index))->setSignedAmount(10 + $index, BankTransaction::TYPE_EXPENSE)->setStatus(BankTransaction::STATUS_REAL);
        }

        $payment = (new MonthlyPayment())->setUser($user)->setNannySnapshotKey('garde-' . $name)->setNannyDisplayName('Garde')->setMonth('2026-06');
        $entities[] = $payment;
        $entities[] = (new MonthlyPaymentAdjustment())->setUser($user)->setNannySnapshotKey('garde-' . $name)->setKind(MonthlyPaymentAdjustment::KIND_MANUAL)->setLabel('Depart')->setAmount(100)->setTargetPayment($payment);
        $nanny = (new Nanny())->setFirstname('Garde')->setLastname(ucfirst($name));
        $container->get(NannyManager::class)->createAndAttach($user, $nanny);
        $template = (new CareTemplate())->setUser($user)->setNanny($nanny)->setName('Semaine');
        $entities[] = $template;
        $entities[] = (new CareSlotPreset())->setUser($user)->setTimes('08:00', '10:00');

        $product = $courses->articles['combino'];
        $store = $courses->stores['Lidl'];
        $receipt = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)
            ->setPurchaseDate(new \DateTime('-2 days'))->setTotalAmount(2)->setDetectedTotal(2)->setAccount($current)
            ->setEncryptedOcrRawText($encrypt("COQUILLETTES 2,00\nTOTAL 2,00"));
        $receipt->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($encrypt('COQUILLETTES'))->setProduct($product)->setCategory($product->getCategory())
            ->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice(2)->setLineTotal(2)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        $entities[] = $receipt;
        foreach ($entities as $entity) {
            $manager->persist($entity);
        }
        $manager->flush();
        if ($this->own === []) {
            $this->own = array_map(static fn (object $entity): string => (string) $entity->getPublicId(), [
                'operation' => $operations[0], 'loan' => $loan, 'category' => $category, 'payment' => $payment, 'template' => $template, 'nanny' => $nanny,
                'product' => $product, 'family' => $product->getCategory(), 'store' => $store, 'receipt' => $receipt,
            ]);
        }

        return $user;
    }
}
