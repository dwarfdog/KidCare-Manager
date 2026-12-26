<?php

namespace App\Tests\Functional;

use App\Command\DatabaseBackupCommand;
use App\Service\BankIncomingStore;
use App\Service\Course\CourseAttachmentStorage;
use App\Service\Course\CoursePendingUploadStore;
use App\Service\Course\Label\CourseLabelPhotoStore;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Une suite de tests n'ecrit ni n'efface rien dans les dossiers de l'application: base, tickets, sauvegardes, envois en
 * attente.
 */
final class TestFoldersTest extends KernelTestCase
{
    private const REAL = ['/bdd', '/docs', '/var/bank_incoming', '/var/course-pending-uploads', '/var/backups', '/var/courses'];

    public function testEveryWorkingFolderIsATestFolder(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $value = static fn (object $service, string $property): string => (string) (new \ReflectionProperty($service, $property))->getValue($service);
        $folders = [
            'base' => dirname((string) $container->get(Connection::class)->getParams()['path']),
            'tickets' => $container->get(CourseAttachmentStorage::class)->directory(),
            'etiquettes' => $container->get(CourseLabelPhotoStore::class)->directory(),
            'releves' => $value($container->get(BankIncomingStore::class), 'directory'),
            'envois' => $value($container->get(CoursePendingUploadStore::class), 'directory'),
            'sauvegardes' => $value($container->get(DatabaseBackupCommand::class), 'defaultDirectory'),
        ];
        $project = strtolower(str_replace('\\', '/', (string) $container->getParameter('kernel.project_dir')));
        foreach ($folders as $name => $folder) {
            $folder = strtolower(str_replace('\\', '/', $folder));
            foreach (self::REAL as $real) {
                self::assertFalse(str_starts_with($folder . '/', $project . $real . '/'), $name . ' : ' . $folder);
            }
        }
    }

    public function testASuiteRefusesTheBaseOfTheApplication(): void
    {
        $guard = dirname(__DIR__) . '/real_base_guard.php';
        foreach (['sqlite:///%kernel.project_dir%/bdd/data.db' => 1, 'sqlite:///C:\\projet\\bdd\\copie.db' => 1, 'sqlite:///%kernel.project_dir%/var/test.db' => 0] as $url => $code) {
            $process = new Process([(string) (new PhpExecutableFinder())->find(false), '-d', 'variables_order=EGPCS', $guard], null, ['DATABASE_URL' => $url]);
            $process->run();
            self::assertSame($code, $process->getExitCode(), $url . ' ' . $process->getErrorOutput());
        }
        foreach ([dirname(__DIR__) . '/bootstrap.php', ...(glob(dirname(__DIR__) . '/Fixtures/*.php') ?: [])] as $entry) {
            $source = (string) file_get_contents($entry);
            if (str_contains($source, 'bootEnv')) {
                self::assertStringContainsString('real_base_guard.php', $source, $entry);
            }
        }
    }
}
