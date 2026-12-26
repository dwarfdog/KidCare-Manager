<?php

namespace App\Tests\Functional;

use App\Command\CourseCorpusCommand;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Jeu de tickets de reference (app:courses:corpus): la lecture d'un dossier est enregistree, puis toute
 * lecture differente est signalee, ecart par ecart, avec un code de retour d'echec.
 */
final class CourseCorpusCommandTest extends KernelTestCase
{
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/corpus-' . bin2hex(random_bytes(6));
        mkdir($this->folder . '/scans', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (['/scans/ticket-1.txt', '/scans/ticket-2.txt', '/scans/casse.pdf', '/reference.json', '/reference.json.bak', '/lecture.json'] as $file) {
            @unlink($this->folder . $file);
        }
        @rmdir($this->folder . '/scans');
        @rmdir($this->folder);
        parent::tearDown();
    }

    public function testTheFolderIsRecordedThenAnyOtherReadingIsReported(): void
    {
        file_put_contents($this->folder . '/scans/ticket-1.txt', "SUPERMARCHE EXEMPLE\n03/10/2026\nPAIN 1,20\nLAIT 0,95\nTOTAL 2,15\n");
        $tester = new CommandTester((new Application(self::bootKernel()))->find('app:courses:corpus'));

        // Sans reference: rien n'est compare, le controle echoue et le dit (il passerait sinon pour reussi).
        self::assertSame(1, $tester->execute(['folder' => $this->folder, '--report' => $this->folder . '/lecture.json']));
        self::assertStringContainsString('Aucune référence', $tester->getDisplay());
        self::assertFileDoesNotExist($this->folder . '/reference.json');
        $read = json_decode((string) file_get_contents($this->folder . '/lecture.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['scans/ticket-1.txt'], array_keys($read['files']));
        self::assertSame(2.15, $read['files']['scans/ticket-1.txt'][0]['total']);
        self::assertTrue($read['files']['scans/ticket-1.txt'][0]['balanced']);

        // La lecture verifiee devient la lecture attendue; relue telle quelle, elle est identique.
        self::assertSame(0, $tester->execute(['folder' => $this->folder, '--update' => true]));
        self::assertFileExists($this->folder . '/reference.json');
        self::assertSame(0, $tester->execute(['folder' => $this->folder]));
        self::assertStringContainsString('1 fichier(s) lu(s) comme la référence', $tester->getDisplay());

        // Le meme fichier lu autrement (ici son contenu change, comme le ferait un lecteur retouche): l'ecart est dit.
        file_put_contents($this->folder . '/scans/ticket-1.txt', "SUPERMARCHE EXEMPLE\n03/10/2026\nPAIN 1,20\nLAIT 0,99\nTOTAL 2,19\n");
        file_put_contents($this->folder . '/scans/ticket-2.txt', "SUPERMARCHE EXEMPLE\n04/10/2026\nSEL 0,50\nTOTAL 0,50\n");
        self::assertSame(1, $tester->execute(['folder' => $this->folder]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('total : 2.15 → 2.19', $display);
        self::assertStringContainsString('1 fichier(s) lu(s) autrement que la référence', $display);
        self::assertStringContainsString('pas encore dans la référence', $display);
        // --only ne relit qu'une partie du dossier, et ne declare pas « manquants » les autres fichiers.
        self::assertSame(0, $tester->execute(['folder' => $this->folder, '--only' => 'ticket-2']));
        self::assertSame(1, $tester->execute(['folder' => $this->folder, '--only' => 'ticket-2', '--update' => true]));

        // Un fichier retire du dossier est signale.
        unlink($this->folder . '/scans/ticket-2.txt');
        file_put_contents($this->folder . '/scans/ticket-1.txt', "SUPERMARCHE EXEMPLE\n03/10/2026\nPAIN 1,20\nLAIT 0,95\nTOTAL 2,15\n");
        self::assertSame(0, $tester->execute(['folder' => $this->folder]));
        unlink($this->folder . '/scans/ticket-1.txt');
        file_put_contents($this->folder . '/scans/ticket-2.txt', "SUPERMARCHE EXEMPLE\n04/10/2026\nSEL 0,50\nTOTAL 0,50\n");
        self::assertSame(1, $tester->execute(['folder' => $this->folder]));
        self::assertStringContainsString('le fichier n\'est plus là', $tester->getDisplay());
    }

    /**
     * La reference n'est pas dans Git: une lecture en echec (outil absent, fichier illisible) ne doit pas
     * l'ecraser, et l'ancienne reference est gardee a cote avant d'etre remplacee.
     */
    public function testAFailedReadingNeverReplacesTheReferenceAndTheFormerOneIsKept(): void
    {
        file_put_contents($this->folder . '/scans/ticket-1.txt', "SUPERMARCHE EXEMPLE\n03/10/2026\nPAIN 1,20\nLAIT 0,95\nTOTAL 2,15\n");
        $tester = new CommandTester((new Application(self::bootKernel()))->find('app:courses:corpus'));
        self::assertSame(0, $tester->execute(['folder' => $this->folder, '--update' => true]));
        $reference = (string) file_get_contents($this->folder . '/reference.json');

        // Un fichier que rien ne sait lire: la reference reste telle quelle.
        file_put_contents($this->folder . '/scans/casse.pdf', "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n\x00\x01\x02 fichier coupe");
        self::assertSame(1, $tester->execute(['folder' => $this->folder, '--update' => true]));
        self::assertStringContainsString('la référence n\'est pas modifiée', $tester->getDisplay());
        self::assertSame($reference, (string) file_get_contents($this->folder . '/reference.json'));

        // Lecture reussie: la reference est remplacee, l'ancienne gardee en « .bak ».
        unlink($this->folder . '/scans/casse.pdf');
        file_put_contents($this->folder . '/scans/ticket-2.txt', "SUPERMARCHE EXEMPLE\n04/10/2026\nSEL 0,50\nTOTAL 0,50\n");
        self::assertSame(0, $tester->execute(['folder' => $this->folder, '--update' => true]));
        self::assertSame($reference, (string) file_get_contents($this->folder . '/reference.json.bak'));
        self::assertStringContainsString('ticket-2.txt', (string) file_get_contents($this->folder . '/reference.json'));
    }

    public function testDifferencesAreSaidLineByLine(): void
    {
        $line = static fn (string $label, float $total): array => [$label, 1.0, 'piece', $total, $total, 0.0, 'product'];
        $before = [['format' => 'lidl', 'store' => 'Lidl', 'chain' => 'Lidl', 'date' => '2026-10-03', 'total' => 2.15, 'sum' => 2.15, 'balanced' => true, 'payments' => [['card', 2.15]], 'lines' => [$line('PAIN', 1.20), $line('LAIT', 0.95)]]];
        self::assertSame([], CourseCorpusCommand::differences($before, $before));

        $after = $before;
        $after[0]['lines'][1] = $line('LAIT', 0.59);
        $after[0]['sum'] = 1.79;
        $after[0]['balanced'] = false;
        $differences = CourseCorpusCommand::differences($before, $after);
        self::assertContains('somme des lignes : 2.15 → 1.79', $differences);
        self::assertContains('tombe juste : oui → non', $differences);
        self::assertCount(3, $differences);
        self::assertStringStartsWith('ligne 2 : ', $differences[2]);

        // Une ligne en moins: le compte, et la ligne disparue.
        $shorter = $before;
        array_pop($shorter[0]['lines']);
        $differences = CourseCorpusCommand::differences($before, $shorter);
        self::assertContains('nombre de lignes : 2 → 1', $differences);
        self::assertCount(1, array_filter($differences, static fn (string $text): bool => str_starts_with($text, 'ligne disparue : ')));
        // Une lecture qui echoue la ou elle reussissait.
        self::assertSame(['lecture : réussie → échec (Aucun texte)'], CourseCorpusCommand::differences($before, [['error' => 'Aucun texte']]));
    }
}
