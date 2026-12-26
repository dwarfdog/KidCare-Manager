<?php

namespace App\Tests\Functional;

use App\Entity\BankCategory;
use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\User;
use App\EventSubscriber\WholeFormSubscriber;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Un ticket de 300 lignes, dont le formulaire depasse ce que PHP lit par defaut (max_input_vars): confirme puis corrige
 * en entier quand la page regroupe ses champs, refuse sans rien perdre quand l'envoi arrive coupe. Meme chose pour la
 * taille annoncee, 2000 lignes, et juste au-dessus.
 */
final class LongReceiptFormTest extends WebTestCase
{
    private const LINES = 300;

    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private CourseReceipt $receipt;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->manager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->manager->getMetadataFactory()->getAllMetadata();
        $schema = new SchemaTool($this->manager);
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
        $secret = fn (string $text): string => (string) static::getContainer()->get(BankEncryptionService::class)->encrypt($text);
        $user = (new User())->setUsername('longueur')->setPassword('test-password')->setEmail('longueur@example.test')->setEmailVerified(true);
        $bank = (new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE);
        $family = (new CourseCategory())->setUser($user)->setName('Épicerie')->setParentCategory($bank);
        $store = (new CourseStore())->setUser($user)->setEncryptedName($secret('Marché Exemple'))->setChain('Exemple')->setCountry('FR');
        $product = (new CourseProduct())->setUser($user)->setEncryptedName($secret('PATES'))->setCategory($family);
        $this->receipt = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)
            ->setPurchaseDate(new \DateTime('2026-11-07'))->setTotalAmount(self::LINES)->setDetectedTotal(self::LINES);
        for ($line = 1; $line <= self::LINES; ++$line) {
            $this->receipt->addLine($this->line($line, $user, $product, $family));
        }
        foreach ([$user, $bank, $family, $store, $product, $this->receipt] as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->flush();
        $this->client->loginUser($user);
    }

    public function testThreeHundredLinesAreConfirmedThenCorrected(): void
    {
        $url = '/courses/receipts/' . $this->receipt->getPublicId();
        foreach (['/review', '/edit'] as $step) {
            $fields = $this->fields($this->client->request('GET', $url . $step));
            self::assertGreaterThan(4 * 1000, count($fields));
            $fields['payments[0][account]'] = 'outside';
            if ($step === '/edit') {
                $fields['lines[' . (self::LINES - 1) . '][rawLabel]'] = 'PATES DERNIERE';
            }
            $token = $fields['_token'];
            unset($fields['_token']);
            $this->client->request('POST', $url . $step, ['_token' => $token, WholeFormSubscriber::PACKED => json_encode(array_map(null, array_keys($fields), array_values($fields)), JSON_THROW_ON_ERROR)]);
            self::assertResponseRedirects($url, null, $step);
        }
        self::assertSame(['confirmed', self::LINES, '300.00', 'PATES 1', 'PATES DERNIERE'], $this->saved());
    }

    /**
     * Le ticket, avec trois paiements, est enregistre en entier.
     *
     * @dataProvider longest
     */
    public function testTheAnnouncedSizeReallyPasses(int $lines): void
    {
        [$user, $product, $family] = [$this->receipt->getUser(), $this->receipt->getLines()->first()->getProduct(), $this->receipt->getLines()->first()->getCategory()];
        for ($line = self::LINES + 1; $line <= $lines; ++$line) {
            $this->receipt->addLine($this->line($line, $user, $product, $family));
        }
        $this->receipt->setTotalAmount($lines)->setDetectedTotal($lines);
        $this->manager->flush();
        $this->manager->clear();
        $url = '/courses/receipts/' . $this->receipt->getPublicId();
        $fields = $this->fields($this->client->request('GET', $url . '/review'));
        self::assertGreaterThan(15 * $lines, count($fields));
        foreach ([$lines - 20, 10, 10] as $rank => $amount) {
            $fields['payments[' . $rank . '][kind]'] = 'card';
            $fields['payments[' . $rank . '][amount]'] = (string) $amount;
            $fields['payments[' . $rank . '][account]'] = 'outside';
        }
        $token = $fields['_token'];
        unset($fields['_token']);
        $this->client->request('POST', $url . '/review', ['_token' => $token, WholeFormSubscriber::PACKED => json_encode(array_map(null, array_keys($fields), array_values($fields)), JSON_THROW_ON_ERROR)]);
        self::assertResponseRedirects($url);
        self::assertSame(['confirmed', $lines, $lines . '.00', 'PATES 1', 'PATES ' . $lines], $this->saved());
    }

    /** @return iterable<string, array{int}> */
    public static function longest(): iterable
    {
        yield '2000 lignes' => [2000];
        yield '2001 lignes' => [2001];
    }

    public function testACutFormSavesNothingAndKeepsWhatWasTyped(): void
    {
        $url = '/courses/receipts/' . $this->receipt->getPublicId() . '/review';
        $fields = $this->fields($this->client->request('GET', $url));
        $last = 'lines[' . (self::LINES - 1) . '][rawLabel]';
        $fields[$last] = 'PATES TAPEES';
        // Ce que PHP garde d'un envoi trop long, et le texte complet de l'envoi.
        $read = [];
        foreach (array_slice($fields, 0, 1000, true) as $name => $value) {
            $read[] = urlencode($name) . '=' . urlencode($value);
        }
        parse_str(implode('&', $read), $read);
        // Page rechargee: le navigateur renvoie le meme envoi, et la saisie s'affiche de nouveau.
        foreach (['refus', 'page rechargee'] as $step) {
            $page = $this->client->request('POST', $url, $read, [], [], http_build_query($fields));
            self::assertStringContainsString('Rien n\'a été enregistré : le script de la page ne s\'est pas chargé', $page->filter('main')->text(), $step);
            self::assertStringContainsString('votre saisie s\'affiche de nouveau ci-dessous', $page->filter('main')->text(), $step);
            self::assertSame('PATES TAPEES', $page->filter('[name="' . $last . '"]')->attr('value'), $step);
            self::assertSame(['pending_review', self::LINES, '300.00', 'PATES 1', 'PATES 300'], $this->saved(), $step);
        }
    }

    public function testAnExpiredSessionAsksToSignInWhateverTheFormSent(): void
    {
        $this->client->getCookieJar()->clear();
        $url = '/courses/receipts/' . $this->receipt->getPublicId() . '/review';
        foreach ([['a' => '1'], [WholeFormSubscriber::PACKED => '[["a","1"]]']] as $fields) {
            $this->client->request('POST', $url, $fields);
            self::assertResponseRedirects();
            self::assertStringEndsWith('/login', (string) $this->client->getResponse()->headers->get('Location'));
        }
    }

    private function line(int $number, User $user, CourseProduct $product, CourseCategory $family): CourseReceiptLine
    {
        return (new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel((string) static::getContainer()->get(BankEncryptionService::class)->encrypt('PATES ' . $number))->setProduct($product)->setCategory($family)
            ->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice(1.0)->setLineTotal(1.0)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH);
    }

    /** @return array<string, string> champs du formulaire de relecture, dans l'ordre */
    private function fields(Crawler $page): array
    {
        self::assertResponseIsSuccessful();

        return $page->filter('form[data-controller~="course-receipt-review"]')->form()->getValues();
    }

    /** @return array{string, int, string, string, string} etat, lignes, total, premier et dernier libelles ecrits */
    private function saved(): array
    {
        $this->manager->clear();
        $receipt = $this->manager->getRepository(CourseReceipt::class)->findOneBy(['publicId' => $this->receipt->getPublicId()]);
        $labels = array_map(fn (CourseReceiptLine $line): string => (string) static::getContainer()->get(BankEncryptionService::class)->decrypt($line->getEncryptedRawLabel()), $receipt->getLines()->toArray());

        return [$receipt->getStatus(), count($labels), number_format((float) $receipt->getTotalAmount(), 2, '.', ''), $labels[0], $labels[array_key_last($labels)]];
    }
}
