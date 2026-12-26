<?php

namespace App\Doctrine;

use Doctrine\DBAL\Platforms\AbstractPlatform;

/** Texte chiffre toujours present: une valeur vide se lit '' et non null. Voir EncryptedTextType. */
final class EncryptedNameType extends EncryptedTextType
{
    public function getName(): string
    {
        return 'encrypted_name';
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): string
    {
        return parent::convertToDatabaseValue($value, $platform) ?? '';
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): string
    {
        return (string) parent::convertToPHPValue($value, $platform);
    }
}
