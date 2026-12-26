<?php

namespace App\Doctrine;

use App\Service\BankEncryptionService;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

/**
 * Colonne chiffree dont la propriete se lit et s'ecrit en clair: le chiffrement (BankEncryptionService) se fait a
 * l'entree et a la sortie de la base. Un texte vide est enregistre comme une valeur absente.
 *
 * Une telle colonne ne se compare, ne se trie et ne se cherche pas en SQL (deux chiffrements du meme texte different):
 * les recherches passent par une empreinte (App\Service\Course\CourseTextKey), les tris se font en PHP.
 */
class EncryptedTextType extends Type
{
    /** @var (\Closure(): BankEncryptionService)|null */
    private static ?\Closure $encryption = null;

    /** @param \Closure(): BankEncryptionService $encryption pose a chaque connexion (EncryptedTypesMiddleware) */
    public static function useEncryption(\Closure $encryption): void
    {
        self::$encryption = $encryption;
    }

    protected static function encryption(): BankEncryptionService
    {
        return self::$encryption !== null ? (self::$encryption)() : throw new \LogicException('Aucune cle de chiffrement: les colonnes chiffrees se lisent par la connexion de l\'application.');
    }

    public function getName(): string
    {
        return 'encrypted_text';
    }

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return isset($column['length']) ? $platform->getStringTypeDeclarationSQL($column) : $platform->getClobTypeDeclarationSQL($column);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        return $value !== null && $value !== '' ? self::encryption()->encrypt((string) $value) : null;
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        // BankEncryptionService rend tel quel un texte non chiffre (anciennes lignes de la Banque). Ici il n'en existe
        // pas: en rendre un cacherait une ecriture faite sans chiffrement. La valeur n'est jamais citee.
        if (!str_starts_with((string) $value, 'v1:')) {
            throw new \RuntimeException('Une valeur n\'est pas chiffrée dans la base. Contrôle : php bin/console app:courses:encrypt-texts --dry-run.');
        }

        return self::encryption()->decrypt((string) $value);
    }
}
