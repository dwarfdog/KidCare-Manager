<?php

use App\Entity\CourseAiChange;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseAiJournal;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__, 2) . '/.env');
require dirname(__DIR__) . '/real_base_guard.php';

/**
 * Des changements deja faits de chaque nature, pour les filtres du « Journal de Claude » du compte e2e-parent
 * (prepare_e2e.php).
 */
final class E2eJournalFixtureLoader extends KernelTestCase
{
    public static function load(): void
    {
        self::bootKernel();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $encryption = self::getContainer()->get(BankEncryptionService::class);
        $user = $manager->getRepository(User::class)->findOneBy(['username' => 'e2e-parent']) ?? throw new \RuntimeException('Compte e2e-parent absent.');
        foreach ([CourseAiJournal::KIND_RENAME, CourseAiJournal::KIND_MOVE, CourseAiJournal::KIND_FILL, CourseAiJournal::KIND_UNIT] as $kind) {
            $manager->persist((new CourseAiChange())->setUser($user)->setBatchId('lot-journal')->setKind($kind)->setStatus(CourseAiChange::STATUS_APPLIED)
                ->setEncryptedBefore((string) $encryption->encrypt('{}'))->setEncryptedAfter((string) $encryption->encrypt('{}')));
        }
        $manager->flush();
        self::ensureKernelShutdown();
    }
}

E2eJournalFixtureLoader::load();
