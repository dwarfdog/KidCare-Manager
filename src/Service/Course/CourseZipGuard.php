<?php

namespace App\Service\Course;

/**
 * Un fichier DOCX ou XLSX est une archive: quelques centaines de kilo-octets peuvent en cacher des centaines de
 * mega-octets une fois ouverts, et la lecture epuiserait alors la memoire (erreur fatale, qui arreterait aussi les
 * autres lectures en file).
 *
 * La taille reelle est lue dans l'index de l'archive, sans rien decompresser, avant de confier le fichier a la
 * bibliotheque de lecture.
 */
final class CourseZipGuard
{
    /** Taille maximale du contenu une fois decompresse. Un ticket ou un export de commande en est tres loin. */
    public const MAX_BYTES = 50 * 1024 * 1024;

    /** @throws CourseReadingException quand le contenu decompresse depasse la limite */
    public static function assertReasonable(string $filePath): void
    {
        if (!class_exists(\ZipArchive::class)) {
            return;
        }
        $zip = new \ZipArchive();
        // Pas une archive (ancien format .xls, par exemple): rien a controler ici.
        if ($zip->open($filePath, \ZipArchive::RDONLY) !== true) {
            return;
        }
        $total = 0;
        for ($index = 0; $index < $zip->numFiles; ++$index) {
            $total += (int) ($zip->statIndex($index)['size'] ?? 0);
        }
        $zip->close();
        if ($total > self::MAX_BYTES) {
            throw new CourseReadingException(sprintf('Ce fichier contient %d Mo une fois décompressé : c\'est trop pour être lu (limite : %d Mo).', (int) ceil($total / 1048576), (int) (self::MAX_BYTES / 1048576)));
        }
    }

    /**
     * Compte les balises des parties XML d'un document, lues par morceaux: un texte de quelques mega-octets occupe des
     * centaines de mega-octets une fois transforme en objets.
     *
     * @throws CourseReadingException quand le document en porte plus que $limit
     */
    public static function assertFewTags(string $filePath, int $limit): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($filePath, \ZipArchive::RDONLY) !== true) {
            return;
        }
        try {
            $tags = 0;
            for ($index = 0; $index < $zip->numFiles; ++$index) {
                $name = (string) $zip->getNameIndex($index);
                $part = preg_match('/\.(?:xml|rels)$/i', $name) === 1 ? $zip->getStream($name) : false;
                while ($part !== false && !feof($part)) {
                    // Une balise fermante n'ajoute pas d'objet.
                    $chunk = (string) fread($part, 65536);
                    $tags += substr_count($chunk, '<') - substr_count($chunk, '</');
                    if ($tags > $limit) {
                        throw new CourseReadingException('Ce document est trop long pour être un ticket : gardez seulement la page du ticket, puis réessayez.');
                    }
                }
            }
        } finally {
            $zip->close();
        }
    }
}
