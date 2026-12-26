<?php

namespace App\Doctrine;

use Doctrine\DBAL\Platforms\AbstractPlatform;

/**
 * Liste ou tableau, enregistre en JSON chiffre; vide, il est enregistre comme une valeur absente. Voir
 * EncryptedTextType.
 */
final class EncryptedJsonType extends EncryptedTextType
{
    public function getName(): string
    {
        return 'encrypted_json';
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        return $value !== null && $value !== [] ? parent::convertToDatabaseValue(json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $platform) : null;
    }

    /** @return array<mixed> */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): array
    {
        $json = (string) parent::convertToPHPValue($value, $platform);

        return $json !== '' ? (array) json_decode($json, true, 512, JSON_THROW_ON_ERROR) : [];
    }
}
