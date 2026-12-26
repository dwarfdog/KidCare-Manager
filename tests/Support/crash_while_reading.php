<?php

use App\Entity\CourseReceipt;
use App\Service\Course\CourseReadingCrashGuard;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

// Lance par CourseTicketFilesTest dans un processus a part: la memoire s'epuise pendant la lecture d'un ticket.
// Arguments: identifiant public du ticket, puis 1 pour une relecture par Claude.
require dirname(__DIR__) . '/bootstrap.php';

(new class('memoire') extends KernelTestCase {
    public static function exhaust(string $publicId, bool $claude): never
    {
        $receipt = self::getContainer()->get(EntityManagerInterface::class)->getRepository(CourseReceipt::class)->findOneBy(['publicId' => $publicId]);
        self::assertNotNull($receipt);
        self::getContainer()->get(CourseReadingCrashGuard::class)->watch($receipt, $claude);
        $held = [];
        while (true) {
            $held[] = str_repeat('x', 1024 * 1024);
        }
    }
})::exhaust($argv[1], $argv[2] === '1');
