<?php

namespace App\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Proxy\ProxyFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Les classes proxy de Doctrine ne sont pas reecrites a chaque page: sous Windows, deux pages demandees en meme temps
 * se disputeraient le fichier (« rename(...) Acces refuse », erreur 500).
 */
final class DoctrineProxiesTest extends KernelTestCase
{
    public function testProxiesAreOnlyWrittenWhenMissingOrChanged(): void
    {
        self::bootKernel();
        $configuration = static::getContainer()->get(EntityManagerInterface::class)->getConfiguration();
        self::assertSame(ProxyFactory::AUTOGENERATE_FILE_NOT_EXISTS_OR_CHANGED, (int) $configuration->getAutoGenerateProxyClasses());
    }
}
