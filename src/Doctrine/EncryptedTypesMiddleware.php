<?php

namespace App\Doctrine;

use App\Service\BankEncryptionService;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/** Donne aux types chiffres (EncryptedTextType) la cle de l'application: Doctrine les cree lui-meme, sans service. */
#[AsMiddleware]
final class EncryptedTypesMiddleware implements Middleware
{
    /** @param \Closure(): BankEncryptionService $encryption */
    public function __construct(#[AutowireServiceClosure(BankEncryptionService::class)] \Closure $encryption)
    {
        EncryptedTextType::useEncryption($encryption);
    }

    public function wrap(Driver $driver): Driver
    {
        return $driver;
    }
}
