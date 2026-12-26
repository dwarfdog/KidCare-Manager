<?php

namespace App\Tests\Unit;

use App\Doctrine\EncryptedJsonType;
use App\Doctrine\EncryptedNameType;
use App\Doctrine\EncryptedTextType;
use App\Service\BankEncryptionService;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use PHPUnit\Framework\TestCase;

/**
 * Une colonne chiffree des Courses ne rend jamais une valeur lisible trouvee dans la base: elle la refuse, sans la
 * citer.
 */
final class EncryptedTypesTest extends TestCase
{
    protected function setUp(): void
    {
        $service = new BankEncryptionService(base64_encode(str_repeat('k', 32)));
        EncryptedTextType::useEncryption(static fn (): BankEncryptionService => $service);
    }

    public function testAReadableValueIsRefusedAndNeverQuoted(): void
    {
        $platform = new SqlitePlatform();
        foreach ([new EncryptedTextType(), new EncryptedNameType(), new EncryptedJsonType()] as $type) {
            foreach (['Magasin Zorblax', '["Zorblax"]', '0'] as $readable) {
                try {
                    $type->convertToPHPValue($readable, $platform);
                    self::fail($type::class . ' a rendu une valeur lisible.');
                } catch (\RuntimeException $error) {
                    self::assertStringContainsString('app:courses:encrypt-texts', $error->getMessage());
                    self::assertStringNotContainsString('Zorblax', $error->getMessage());
                }
            }
        }
    }

    public function testAnEncryptedOrAbsentValueIsReadAsBefore(): void
    {
        $platform = new SqlitePlatform();
        $text = new EncryptedTextType();
        $stored = $text->convertToDatabaseValue('Magasin Zorblax', $platform);
        self::assertStringStartsWith('v1:', (string) $stored);
        self::assertSame('Magasin Zorblax', $text->convertToPHPValue($stored, $platform));
        self::assertSame([null, null, '', []], [$text->convertToPHPValue(null, $platform), $text->convertToPHPValue('', $platform), (new EncryptedNameType())->convertToPHPValue('', $platform), (new EncryptedJsonType())->convertToPHPValue(null, $platform)]);
    }
}
