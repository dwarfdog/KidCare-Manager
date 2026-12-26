<?php

use App\Entity\User;
use App\Service\Course\CourseSubcategorySeeder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

// La liste inventee et le palier de budget des prix du jour, puis les sous-categories de depart: de quoi ranger.
require __DIR__ . '/prepare_day_prices_e2e.php';

final class E2eTidyFixtureLoader extends KernelTestCase
{
    public static function load(): void
    {
        self::bootKernel();
        $user = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['username' => 'e2e-parent']) ?? throw new \RuntimeException('Compte e2e-parent absent.');
        self::getContainer()->get(CourseSubcategorySeeder::class)->seed($user);
        self::ensureKernelShutdown();
    }
}

E2eTidyFixtureLoader::load();
