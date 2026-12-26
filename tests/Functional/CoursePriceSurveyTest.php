<?php

namespace App\Tests\Functional;

use App\Entity\CoursePriceObservation;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CoursePriceSurveyBuilder;
use App\Service\Course\CoursePriceSurveyImporter;
use App\Service\Course\CoursePriceSurveyReader;
use App\Tests\Support\ShopListFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;

/**
 * Le releve de prix, du fichier telecharge au prix vu en rayon: contenu et mise en page du .xlsx, relecture apres des
 * retouches a la main, anomalies, second import du meme fichier, comptes separes.
 *
 * Tout est invente.
 */
final class CoursePriceSurveyTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private User $user;
    private ShopListFixture $fixture;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->manager = static::getContainer()->get(EntityManagerInterface::class);
        $schema = new SchemaTool($this->manager);
        $schema->dropSchema($this->manager->getMetadataFactory()->getAllMetadata());
        $schema->createSchema($this->manager->getMetadataFactory()->getAllMetadata());
        $this->user = $this->account('releve');
        $this->fixture = new ShopListFixture($this->manager, static::getContainer()->get(BankEncryptionService::class), static::getContainer()->get(CourseCategorySeeder::class), $this->user);
        $this->client->loginUser($this->user);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->files, is_file(...)));
        parent::tearDown();
    }

    public function testTheFileHoldsOneRowPerArticleReadyToPrintAndFill(): void
    {
        $sheet = $this->load($this->survey())->getActiveSheet();

        // Neuf articles, en rang; familles en bandeau, types de A a Z.
        $rows = $this->rows($sheet);
        self::assertCount(9, $rows);
        self::assertSame(['Café moulu', 'Coquillettes', 'Coquillettes', 'Farine', 'Pâté de campagne'], array_values(array_filter(array_map(static fn (string $name): string => explode("\n", $name)[0], array_keys($rows)), static fn (string $type): bool => in_array($type, ['Café moulu', 'Coquillettes', 'Farine', 'Pâté de campagne'], true))));

        // Auchan (D a F) puis Lidl (G a I).
        self::assertSame(['Auchan Exempleville', 'Lidl Exempleville'], [$sheet->getCell('D4')->getValue(), $sheet->getCell('G4')->getValue()]);
        $pasta = $rows["Coquillettes\nCombino · 500 g"];
        self::assertSame('la pièce', $sheet->getCell('C' . $pasta)->getValue());
        self::assertNull($sheet->getCell('D' . $pasta)->getValue());
        self::assertEqualsWithDelta(0.89, $sheet->getCell('G' . $pasta)->getValue(), 0.0001);
        self::assertSame((new \DateTimeImmutable('-10 days'))->format('d/m/y') . " · ticket\n1,78 € / kg", $sheet->getCell('H' . $pasta)->getValue());
        self::assertNull($sheet->getCell('I' . $pasta)->getValue());
        // Promotions: le prix paye en caisse, et le prix normal ou la fin de l'offre.
        $butter = $rows["Beurre doux\nPrésage · 250 g"];
        self::assertEqualsWithDelta(1.80, $sheet->getCell('G' . $butter)->getValue(), 0.0001);
        self::assertStringContainsString('PROMO (normal 2,40 €)', $sheet->getCell('H' . $butter)->getValue());
        self::assertStringContainsString('PROMO jusqu\'au', $sheet->getCell('H' . $rows["Lait demi-écrémé\nMilbona · 1 l"])->getValue());
        // Vendu au poids.
        $apples = $rows["Pommes\nPOMMES VRAC"];
        self::assertSame('le kg', $sheet->getCell('C' . $apples)->getValue());
        self::assertStringContainsString('€ / kg', $sheet->getStyle('G' . $apples)->getNumberFormat()->getFormatCode());

        // Technique masque, volets figes, seules les cases a remplir se modifient.
        self::assertFalse($sheet->getColumnDimension('A')->getVisible());
        self::assertFalse($sheet->getRowDimension(1)->getVisible());
        self::assertSame('D7', $sheet->getFreezePane());
        self::assertTrue($sheet->getProtection()->getSheet());
        self::assertSame(['unprotected', 'unprotected', 'inherit'], [$sheet->getStyle('I' . $pasta)->getProtection()->getLocked(), $sheet->getStyle('I5')->getProtection()->getLocked(), $sheet->getStyle('G' . $pasta)->getProtection()->getLocked()]);
        $print = $sheet->getPageSetup();
        self::assertSame(['landscape', 9, 1, 0], [$print->getOrientation(), $print->getPaperSize(), $print->getFitToWidth(), $print->getFitToHeight()]);
        self::assertSame([[4, 6], ['A', 'C']], [$print->getRowsToRepeatAtTop(), $print->getColumnsToRepeatAtLeft()]);
        self::assertStringEndsWith((string) max($rows), $print->getPrintArea());
        foreach ($sheet->getCoordinates() as $ref) {
            self::assertNotSame(DataType::TYPE_FORMULA, $sheet->getCell($ref)->getDataType(), $ref);
        }
    }

    public function testHandEditsAreReadAndDoubtfulLinesAreSetAside(): void
    {
        $book = $this->load($this->survey());
        $sheet = $book->getActiveSheet();
        $rows = $this->rows($sheet);
        $sheet->setCellValueExplicit('I' . $rows["Coquillettes\nCombino · 500 g"], ' 0,95 € ', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('I' . $rows["Coquillettes\nPanzani · 1 kg"], '2.40', DataType::TYPE_STRING);
        $sheet->setCellValue('F' . $rows["Coquillettes\nPanzani · 1 kg"], 21);
        $sheet->setCellValue('I' . $rows["Œufs\nFerme Test · 6 œufs"], 'rupture');
        $sheet->setCellValue('I' . $rows["Beurre doux\nPrésage · 250 g"], 0);
        $sheet->setCellValue('F' . $rows["Beurre doux\nPrésage · 250 g"], '=1+1');
        $sheet->setCellValue('I' . $rows["Pommes\nPOMMES VRAC"], 2.59);
        $sheet->setCellValue('I5', (new \DateTimeImmutable('-1 day'))->format('d/m/Y'));
        $sheet->setCellValue('F' . (max($rows) + 1), 3.5);
        $sheet->setCellValue('B' . (max($rows) + 1), 'Article écrit à la main');
        $sheet->removeRow($rows["Farine\nBelbake · 1 kg"]);
        $preview = $this->preview($this->save($book));

        $lines = $this->lines($preview);
        self::assertSame(['ok', 0.95, 'piece'], $this->short($lines['Combino · 500 g|Lidl Exempleville']));
        self::assertSame((new \DateTimeImmutable('-1 day'))->format('Y-m-d'), $lines['Combino · 500 g|Lidl Exempleville']['date']->format('Y-m-d'));
        self::assertEqualsWithDelta(0.0674, $lines['Combino · 500 g|Lidl Exempleville']['variation'], 0.0001);
        self::assertSame(['ok', 2.4, 'piece'], $this->short($lines['Panzani · 1 kg|Lidl Exempleville']));
        // Une virgule oubliee: 21 € au lieu de 2,10 €.
        self::assertSame(['check', 21.0, 'piece'], $this->short($lines['Panzani · 1 kg|Auchan Exempleville']));
        self::assertStringContainsString('30 %', $lines['Panzani · 1 kg|Auchan Exempleville']['reasons'][0]);
        self::assertSame(date('Y-m-d'), $lines['Panzani · 1 kg|Auchan Exempleville']['date']->format('Y-m-d'));
        self::assertSame(['ok', 2.59, 'kg'], $this->short($lines['POMMES VRAC|Lidl Exempleville']));
        foreach (['Ferme Test · 6 œufs|Lidl Exempleville' => 'Prix illisible', 'Présage · 250 g|Lidl Exempleville' => 'Prix nul ou négatif', 'Présage · 250 g|Auchan Exempleville' => 'La case contient une formule : écrivez le prix lui-même', '|Auchan Exempleville' => 'Ligne ajoutée à la main ou sans identifiant : article inconnu'] as $key => $reason) {
            self::assertSame('blocked', $lines[$key]['state'], $key);
            self::assertContains($reason, $lines[$key]['reasons']);
        }
        self::assertCount(8, $preview['lines']);
        self::assertSame(['Un article du fichier d\'origine n\'y est plus (ligne supprimée) : rien ne sera enregistré pour lui.'], $preview['warnings']);
        self::assertSame(0, $this->shelfCount());
    }

    public function testMovedRowsAndColumnsAreFlaggedAndNeverMisattributed(): void
    {
        $book = $this->load($this->survey());
        $sheet = $book->getActiveSheet();
        $rows = $this->rows($sheet);
        $combino = $rows["Coquillettes\nCombino · 500 g"];
        $panzani = $rows["Coquillettes\nPanzani · 1 kg"];
        $sheet->setCellValue('I' . $combino, 0.9);
        $sheet->setCellValue('I' . $panzani, 2.3);
        // Le texte de deux lignes echange, sans leurs identifiants masques.
        $text = $sheet->getCell('B' . $combino)->getValue();
        $sheet->setCellValue('B' . $combino, $sheet->getCell('B' . $panzani)->getValue());
        $sheet->setCellValue('B' . $panzani, $text);
        $lines = $this->lines($this->preview($this->save($book)));
        self::assertSame('check', $lines['Combino · 500 g|Lidl Exempleville']['state']);
        self::assertStringContainsString('n\'est plus celui écrit à l\'origine pour cet article', $lines['Combino · 500 g|Lidl Exempleville']['reasons'][0]);

        // Les colonnes entieres de deux magasins echangees, identifiants compris: chaque prix reste a son magasin.
        $book = $this->load($this->survey());
        $sheet = $book->getActiveSheet();
        $sheet->setCellValue('F' . $panzani, 2.2);
        $sheet->setCellValue('I' . $panzani, 2.3);
        $sheet->unmergeCells('D4:F4')->unmergeCells('G4:I4')->unmergeCells('D5:E5')->unmergeCells('G5:H5');
        foreach (['D' => 'G', 'E' => 'H', 'F' => 'I'] as $left => $right) {
            for ($line = 1; $line <= max($rows); ++$line) {
                $kept = $sheet->getCell($left . $line)->getValue();
                $sheet->setCellValue($left . $line, $sheet->getCell($right . $line)->getValue());
                $sheet->setCellValue($right . $line, $kept);
            }
        }
        $lines = $this->lines($this->preview($this->save($book)));
        self::assertSame([2.2, 2.3], [$lines['Panzani · 1 kg|Auchan Exempleville']['price'], $lines['Panzani · 1 kg|Lidl Exempleville']['price']]);
        self::assertContains('Colonne déplacée dans le fichier', [...$lines['Panzani · 1 kg|Auchan Exempleville']['reasons'], ...$lines['Panzani · 1 kg|Lidl Exempleville']['reasons']]);

        // Seuls les noms de magasin echanges: les prix sont a verifier.
        $book = $this->load($this->survey());
        $sheet = $book->getActiveSheet();
        $sheet->setCellValue('F' . $panzani, 2.2);
        $sheet->setCellValue('D4', 'Lidl Exempleville')->setCellValue('G4', 'Auchan Exempleville');
        self::assertSame('check', $this->lines($this->preview($this->save($book)))['Panzani · 1 kg|Auchan Exempleville']['state']);

        // Un magasin supprime, une ligne recopiee.
        $book = $this->load($this->survey());
        $sheet = $book->getActiveSheet();
        $sheet->unmergeCells('G4:I4')->unmergeCells('G5:H5');
        $sheet->removeColumn('G', 3);
        $sheet->setCellValue('F' . $panzani, 2.2);
        $sheet->setCellValue('A' . (max($rows) + 1), $sheet->getCell('A' . $panzani)->getValue());
        $sheet->setCellValue('F' . (max($rows) + 1), 2.5);
        $preview = $this->preview($this->save($book));
        self::assertSame(['Un magasin du fichier d\'origine n\'y est plus (colonne supprimée) : rien ne sera enregistré pour lui.'], $preview['warnings']);
        self::assertSame(['blocked', 'blocked'], array_column($preview['lines'], 'state'));
    }

    public function testNothingIsRecordedBeforeTheConfirmationAndASecondImportMakesNoDuplicate(): void
    {
        $path = $this->filled(['Combino · 500 g' => 0.95, 'Panzani · 1 kg' => 21]);
        $crawler = $this->upload($path);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Aperçu du relevé de prix');
        self::assertCount(1, $crawler->filter('[data-survey-group="ok"] li input[checked]'));
        self::assertCount(0, $crawler->filter('[data-survey-group="check"] li input[checked]'));
        self::assertSame(0, $this->shelfCount());

        $this->confirm($crawler, [(string) $crawler->filter('[data-survey-group="ok"] li input')->attr('value')]);
        self::assertResponseRedirects('/courses/price-survey');
        self::assertSame(1, $this->shelfCount());
        // Meme apercu envoye deux fois: il ne sert qu'une fois.
        $this->confirm($crawler, [(string) $crawler->filter('[data-survey-group="ok"] li input')->attr('value')]);
        self::assertSame(1, $this->shelfCount());

        // Le prix compte partout comme un prix vu en rayon saisi dans l'application.
        $catalog = static::getContainer()->get(CourseCatalog::class);
        $catalog->reset();
        $entry = $catalog->entry($this->user(), 'g' . $this->fixture->articles['combino']->getGroup()->getPublicId());
        $price = array_values(array_filter($entry['articles'], fn (array $article): bool => $article['id'] === $this->fixture->articles['combino']->getPublicId()))[0]['prices'][$this->fixture->stores['Lidl']->getId()];
        self::assertSame([0.95, 'shelf'], [$price['unitPrice'], $price['source']]);

        // Le meme fichier: deja enregistre. Un prix corrige le meme jour: remplace, et dit.
        $crawler = $this->upload($path);
        self::assertCount(1, $crawler->filter('[data-survey-group="same"] li'));
        $crawler = $this->upload($this->filled(['Combino · 500 g' => 0.99]));
        self::assertStringContainsString('Remplace le prix vu en rayon déjà enregistré pour ce jour (0,95 €)', $crawler->filter('[data-survey-group="ok"]')->text());
        $this->confirm($crawler, [(string) $crawler->filter('[data-survey-group="ok"] li input')->attr('value')]);
        $this->manager->clear();
        $shelf = $this->manager->getRepository(CoursePriceObservation::class)->findBy(['source' => CoursePriceObservation::SOURCE_SHELF]);
        self::assertSame([0.99], array_map(static fn (CoursePriceObservation $one): float => $one->getUnitPrice(), $shelf));
    }

    public function testAnEmptySurveyDateIsAskedBeforeAnythingIsRecorded(): void
    {
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $path = $this->filled(['Combino · 500 g' => 0.95]);
        $crawler = $this->send($path);
        self::assertSelectorTextContains('h1', 'Date du relevé de prix');
        // Un seul magasin a des prix: lui seul est demande, aujourd'hui propose.
        self::assertSame([[$today, $today]], $crawler->filter('input[type="date"]')->extract(['value', 'max']));
        self::assertSelectorTextContains('form.card label', 'Lidl Exempleville');

        // Confirmer sans avoir repondu n'enregistre rien.
        $this->client->request('POST', '/courses/price-survey/import', ['_token' => $crawler->filter('form.card input[name="_token"]')->attr('value'), 'file' => $crawler->filter('form.card input[name="file"]')->attr('value'), 'keep' => 'I12,I13']);
        self::assertResponseRedirects('/courses/price-survey');
        self::assertSame(0, $this->shelfCount());

        // Date a venir, impossible ou absente: redemandee.
        $crawler = $this->answer($this->send($path), (new \DateTimeImmutable('+1 day'))->format('Y-m-d'));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('ne peut pas être dans le futur', $crawler->filter('[role="alert"]')->text());
        $crawler = $this->answer($crawler, '2026-02-31');
        self::assertStringContainsString('Indiquez une date valide', $crawler->filter('[role="alert"]')->text());
        $crawler = $this->answer($crawler, null);
        self::assertCount(1, $crawler->filter('input[type="date"]'));

        // Il y a trois jours: c'est cette date qui est enregistree.
        $past = (new \DateTimeImmutable('-3 days'))->format('Y-m-d');
        $crawler = $this->answer($crawler, $past);
        // « Changer la date » redemande, avec la date deja choisie.
        $crawler = $this->answer($crawler, null);
        self::assertSame([$past], $crawler->filter('input[type="date"]')->extract(['value']));
        $crawler = $this->answer($crawler, $past);
        $this->confirm($crawler, [(string) $crawler->filter('[data-survey-group="ok"] li input')->attr('value')]);
        self::assertSame([$past], $this->shelfDates());

        // Le meme fichier: a la meme date, deja enregistre; a une autre date, c'est dit.
        self::assertCount(1, $this->upload($path, date: '-3 days')->filter('[data-survey-group="same"] li'));
        $crawler = $this->upload($path);
        $other = (new \DateTimeImmutable('-3 days'))->format('d/m/Y');
        self::assertStringContainsString('Un prix de ce fichier est déjà enregistré, au même montant, à une autre date (' . $other . ')', $crawler->filter('p[role="alert"]')->text());
        self::assertStringContainsString('Le même prix est déjà enregistré à une autre date, le ' . $other, $crawler->filter('[data-survey-group="ok"]')->text());
        self::assertSame([$past], $this->shelfDates());

        // Une date ecrite dans le fichier n'est pas demandee, et une date envoyee ne la remplace pas.
        $book = $this->load($this->filled(['Combino · 500 g' => 0.97]));
        $book->getActiveSheet()->setCellValue('I5', (new \DateTimeImmutable('-1 day'))->format('d/m/Y'));
        $crawler = $this->send($this->save($book));
        self::assertSelectorTextContains('h1', 'Aperçu du relevé de prix');
        self::assertCount(0, $crawler->filter('form[action$="/preview"]'));
        $this->confirm($crawler, [(string) $crawler->filter('[data-survey-group="ok"] li input')->attr('value')]);
        self::assertSame([$past, (new \DateTimeImmutable('-1 day'))->format('Y-m-d')], $this->shelfDates());
    }

    /** @return list<string> */
    private function shelfDates(): array
    {
        return array_map(static fn (CoursePriceObservation $one): string => $one->getObservedOn()->format('Y-m-d'), $this->manager->getRepository(CoursePriceObservation::class)->findBy(['source' => CoursePriceObservation::SOURCE_SHELF], ['observedOn' => 'ASC']));
    }

    public function testArchivedUnknownAndForeignItemsAreRefused(): void
    {
        $path = $this->filled(['Combino · 500 g' => 0.95, 'Panzani · 1 kg' => 2.3]);
        $this->fixture->articles['combino']->archive();
        $this->manager->flush();
        $lines = $this->lines($this->preview($path));
        self::assertSame(['blocked', ['Article archivé']], [$lines['Combino · 500 g|Lidl Exempleville']['state'], $lines['Combino · 500 g|Lidl Exempleville']['reasons']]);
        self::assertSame('ok', $lines['Panzani · 1 kg|Lidl Exempleville']['state']);

        // Le fichier d'un autre compte: tout est bloque, meme si la page renvoyee pretend garder une ligne.
        $other = $this->account('voisin');
        $this->client->loginUser($other);
        $crawler = $this->upload($path);
        self::assertStringContainsString('préparé depuis un autre compte', $crawler->filter('[role="alert"]')->text());
        self::assertCount(0, $crawler->filter('[data-survey-group="ok"], [data-survey-group="check"]'));
        $this->confirm($crawler, ['I8', 'I9', 'I10', 'I11', 'I12', 'I13']);
        self::assertSame(0, $this->shelfCount());

        // Le marqueur du compte falsifie ne suffit pas: les identifiants sont verifies un par un.
        $book = $this->load($path);
        $marker = explode('|', (string) $book->getActiveSheet()->getCell('A1')->getValue());
        $marker[2] = \App\Service\Course\CoursePriceSurveyFormat::account($other);
        $book->getActiveSheet()->setCellValue('A1', implode('|', $marker));
        $crawler = $this->upload($this->save($book));
        self::assertCount(2, $crawler->filter('[data-survey-group="blocked"] li'));
        self::assertStringContainsString('Article inconnu dans votre compte', $crawler->filter('[data-survey-group="blocked"]')->text());
    }

    public function testOtherFilesAreRefusedCleanly(): void
    {
        $plain = $this->save(new Spreadsheet());
        $macros = $this->survey();
        $zip = new \ZipArchive();
        $zip->open($macros);
        $zip->addFromString('xl/vbaProject.bin', 'x');
        $zip->close();
        $text = $this->path();
        file_put_contents($text, 'article;prix');
        foreach ([[$plain, 'releve.xlsx', 'n\'est pas un relevé de prix'], [$macros, 'releve.xlsx', 'contient des macros'], [$text, 'releve.xlsx', 'Seul un fichier Excel .xlsx'], [$text, 'releve.csv', 'Seul un fichier Excel .xlsx']] as [$path, $name, $message]) {
            $this->upload($path, $name);
            self::assertResponseRedirects('/courses/price-survey');
            $session = $this->client->getRequest()->getSession();
            self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
            self::assertStringContainsString($message, implode(' ', $session->getFlashBag()->get('error')));
        }
        self::assertSame(0, $this->shelfCount());
    }

    public function testTheSelectionScreenAnnouncesTheFileAndSendsIt(): void
    {
        $list = $this->fixture->list->getPublicId();
        $crawler = $this->client->request('GET', '/courses/price-survey?list=' . $list);
        self::assertResponseIsSuccessful();
        self::assertSame('list', $crawler->filter('input[name="scope"][checked]')->attr('value'));
        self::assertSame(['9', '1'], [$crawler->filter('#survey-list option[selected]')->attr('data-articles'), $crawler->filter('#survey-list option[selected]')->attr('data-without')]);
        self::assertSame($crawler->filter('input[name="stores[]"]')->count(), $crawler->filter('input[name="stores[]"][checked]')->count());
        $token = $crawler->filter('form[action$="/file"] input[name="_token"]')->attr('value');

        $lidl = $this->fixture->stores['Lidl']->getPublicId();
        $this->client->request('POST', '/courses/price-survey/file', ['_token' => $token, 'scope' => 'choice', 'picks' => 'g' . $this->fixture->articles['combino']->getGroup()->getPublicId(), 'stores' => [$lidl]]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('releve-prix-' . date('Y-m-d') . '.xlsx', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        $path = $this->path();
        file_put_contents($path, (string) $this->client->getResponse()->getContent());
        self::assertCount(2, $this->rows($this->load($path)->getActiveSheet()));

        $this->client->request('POST', '/courses/price-survey/file', ['_token' => $token, 'scope' => 'choice', 'picks' => '', 'stores' => [$lidl]]);
        self::assertResponseRedirects('/courses/price-survey');
        $this->client->request('POST', '/courses/price-survey/file', ['_token' => 'faux', 'scope' => 'all', 'stores' => [$lidl]]);
        self::assertNotSame(200, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', '/courses/price-survey/preview');
        self::assertResponseRedirects('/courses/price-survey');
    }

    public function testMoreThanFourStoresPrintOnSeveralPages(): void
    {
        for ($index = 1; $index <= 4; ++$index) {
            $this->manager->persist((new \App\Entity\CourseStore())->setUser($this->user())->setEncryptedName((string) static::getContainer()->get(BankEncryptionService::class)->encrypt('Magasin ' . $index))->setChain('Chaine ' . $index)->setCountry('FR'));
        }
        $this->manager->flush();
        static::getContainer()->get(CourseCatalog::class)->reset();
        $sheet = $this->load($this->survey())->getActiveSheet();
        self::assertSame(['P1'], array_keys($sheet->getColumnBreaks()));
        self::assertSame(72, $sheet->getPageSetup()->getScale());
    }

    private function account(string $name): User
    {
        $user = (new User())->setUsername($name)->setPassword('test-password')->setEmail($name . '@example.test')->setEmailVerified(true);
        $this->manager->persist($user);
        $this->manager->flush();

        return $user;
    }

    private function user(): User
    {
        return $this->manager->getRepository(User::class)->findOneBy(['username' => 'releve']);
    }

    /** L'ancien prix se lit de la meme facon dans le fichier et dans l'apercu, prix d'une piece d'un lot compris. */
    public function testTheOldPriceReadsTheSameInTheFileAndInThePreview(): void
    {
        // Un type sans unite de comparaison, dont les paquets n'ont pas le meme nombre d'unites.
        $type = $this->fixture->articles['pate']->setUnitCount(1)->getGroup();
        $type?->setCompare(null, null);
        $this->fixture->articles['eggs6']->setGroup($type)->setUnitCount(3);
        $this->manager->flush();

        $book = $this->load($this->survey());
        $sheet = $book->getActiveSheet();
        $row = array_values(array_filter($this->rows($sheet), static fn (string $name): bool => str_starts_with($name, "Pâté de campagne\nFerme Test"), ARRAY_FILTER_USE_KEY))[0];
        $written = (string) $sheet->getCell('H' . $row)->getValue();
        self::assertSame((new \DateTimeImmutable('-10 days'))->format('d/m/y') . " · ticket\n0,60 € / pièce", $written);
        $sheet->setCellValue('I' . $row, 1.9);

        $line = array_values(array_filter($this->preview($this->save($book))['lines'], static fn (array $line): bool => str_starts_with($line['article'], 'Ferme Test') && $line['store'] === 'Lidl Exempleville'))[0];
        self::assertSame(explode("\n", $written), str_replace(["\u{00A0}", "\u{202F}"], ' ', $line['old']['lines']));
    }

    /** Le fichier de tout le catalogue, dans tous les magasins par ordre alphabetique. */
    private function survey(): string
    {
        $builder = static::getContainer()->get(CoursePriceSurveyBuilder::class);
        $stores = array_values(static::getContainer()->get(CourseCatalog::class)->build($this->user())['stores']);
        usort($stores, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        $path = $this->path();
        file_put_contents($path, $builder->contents($builder->build($this->user(), $builder->select($this->user(), CoursePriceSurveyBuilder::SCOPE_ALL), array_column($stores, 'id'))));

        return $path;
    }

    /** @param array<string, float|int> $prices prix chez Lidl, par article */
    private function filled(array $prices): string
    {
        $book = $this->load($this->survey());
        foreach ($this->rows($book->getActiveSheet()) as $name => $line) {
            $article = explode("\n", $name)[1];
            if (isset($prices[$article])) {
                $book->getActiveSheet()->setCellValue('I' . $line, $prices[$article]);
            }
        }

        return $this->save($book);
    }

    private function path(): string
    {
        return $this->files[] = (string) tempnam(sys_get_temp_dir(), 'releve');
    }

    private function load(string $path): Spreadsheet
    {
        return IOFactory::createReader('Xlsx')->load($path);
    }

    private function save(Spreadsheet $book): string
    {
        $path = $this->path();
        (new Xlsx($book))->save($path);

        return $path;
    }

    /** @return array<string, int> « type\narticle » => ligne */
    private function rows(Worksheet $sheet): array
    {
        $rows = [];
        for ($line = 7; $line <= $sheet->getHighestDataRow(); ++$line) {
            $name = $sheet->getCell('B' . $line)->getValue();
            if ($sheet->getCell('A' . $line)->getValue() !== null) {
                $rows[$name instanceof RichText ? $name->getPlainText() : (string) $name] = $line;
            }
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function preview(string $path): array
    {
        $importer = static::getContainer()->get(CoursePriceSurveyImporter::class);
        $survey = static::getContainer()->get(CoursePriceSurveyReader::class)->read($path);
        $today = new \DateTimeImmutable('today');

        return $importer->preview($this->user(), $survey, $today, array_map(static fn (): \DateTimeImmutable => $today, $importer->undated($this->user(), $survey)));
    }

    /**
     * @param array<string, mixed> $preview
     *
     * @return array<string, array<string, mixed>>
     */
    private function lines(array $preview): array
    {
        return array_column(array_map(static fn (array $line): array => $line + ['name' => $line['article'] . '|' . $line['store']], $preview['lines']), null, 'name');
    }

    /**
     * @param array<string, mixed> $line
     *
     * @return array{string, ?float, string}
     */
    private function short(array $line): array
    {
        return [$line['state'], $line['price'], $line['unit']];
    }

    /** Envoie le fichier; quand la date est demandee, repond $date (aujourd'hui par defaut). */
    private function upload(string $path, string $name = 'releve.xlsx', string $date = 'today'): \Symfony\Component\DomCrawler\Crawler
    {
        $crawler = $this->send($path, $name);

        return $crawler->filter('input[type="date"]')->count() > 0 ? $this->answer($crawler, (new \DateTimeImmutable($date))->format('Y-m-d')) : $crawler;
    }

    private function send(string $path, string $name = 'releve.xlsx'): \Symfony\Component\DomCrawler\Crawler
    {
        $copy = $this->path();
        copy($path, $copy);
        $token = $this->client->request('GET', '/courses/price-survey')->filter('form[enctype] input[name="_token"]')->attr('value');

        return $this->client->request('POST', '/courses/price-survey/preview', ['_token' => $token], ['survey' => new UploadedFile($copy, $name, null, null, true)]);
    }

    /** La reponse a l'ecran « Date du relevé », meme date pour chaque magasin demande; null: aucune date envoyee. */
    private function answer(\Symfony\Component\DomCrawler\Crawler $crawler, ?string $date): \Symfony\Component\DomCrawler\Crawler
    {
        $form = $crawler->filter('form[action$="/preview"]');
        $dates = [];
        foreach ($date !== null ? $form->filter('input[type="date"]')->extract(['name']) : [] as $name) {
            $dates[substr((string) $name, 6, -1)] = $date;
        }

        return $this->client->request('POST', '/courses/price-survey/preview', ['_token' => $form->filter('input[name="_token"]')->attr('value'), 'file' => $form->filter('input[name="file"]')->attr('value'), 'dates' => $dates]);
    }

    /** @param list<string> $keep */
    private function confirm(\Symfony\Component\DomCrawler\Crawler $crawler, array $keep): void
    {
        $form = $crawler->filter('form[action$="/import"]');
        $this->client->request('POST', '/courses/price-survey/import', ['_token' => $form->filter('input[name="_token"]')->attr('value'), 'file' => $form->filter('input[name="file"]')->attr('value'), 'keep' => implode(',', $keep)]);
    }

    private function shelfCount(): int
    {
        return $this->manager->getRepository(CoursePriceObservation::class)->count(['source' => CoursePriceObservation::SOURCE_SHELF]);
    }
}
