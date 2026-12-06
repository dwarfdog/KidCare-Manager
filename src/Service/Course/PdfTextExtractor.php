<?php

namespace App\Service\Course;

use Smalot\PdfParser\Parser as PdfParser;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Gere les deux cas de PDF : texte natif (facture numerique, extrait directement sans OCR) et
 * PDF image (ticket scanne/photographie) qui est rasterise page par page en appelant directement le
 * binaire Ghostscript (voir GHOSTSCRIPT_BINARY_PATH), puis passe a l'OCR local (ImageTextExtractor).
 * Ghostscript seul est requis pour ce second cas ; l'extension PHP Imagick n'est pas utilisee ici
 * (son coder PDF est non fiable sur certains builds Windows).
 */
final class PdfTextExtractor implements CourseTextExtractorInterface, CourseAlternativeTextExtractorInterface
{
    private const MIN_NATIVE_TEXT_LENGTH = 20;
    private const RASTER_RESOLUTION = 300;

    /** Duree maximale de la conversion d'un PDF en images, en secondes. */
    private const RASTER_TIMEOUT = 180;

    public function __construct(
        private readonly ImageTextExtractor $imageExtractor,
        private readonly string $ghostscriptBinaryPath,
    ) {
    }

    public function supports(string $mimeType, string $extension): bool
    {
        return $mimeType === 'application/pdf' || strtolower($extension) === 'pdf';
    }

    public function extract(string $filePath): string
    {
        $nativeText = $this->extractNativeText($filePath);
        if (mb_strlen(trim($nativeText)) >= self::MIN_NATIVE_TEXT_LENGTH) {
            return $nativeText;
        }

        return $this->extractViaOcr($filePath);
    }

    private function extractNativeText(string $filePath): string
    {
        if (!class_exists(PdfParser::class)) {
            return '';
        }

        try {
            $document = (new PdfParser())->parseFile($filePath);

            return $document->getText();
        } catch (\Throwable) {
            return '';
        }
    }

    public function alternatives(string $filePath): iterable
    {
        // Un PDF qui porte son texte n'a pas besoin d'une autre lecture.
        if (mb_strlen(trim($this->extractNativeText($filePath))) >= self::MIN_NATIVE_TEXT_LENGTH || trim($this->ghostscriptBinaryPath) === '') {
            return;
        }

        $tempDir = null;
        try {
            [$tempDir, $pages] = $this->rasterize($filePath);
            if (count($pages) === 1) {
                // Une seule page (le cas d'un ticket scanne): chaque relecture n'est faite que si on la demande.
                yield from $this->imageExtractor->alternatives($pages[0]);

                return;
            }
            $perPage = [];
            foreach ($pages as $pagePath) {
                foreach ($this->imageExtractor->alternatives($pagePath) as $rank => $text) {
                    $perPage[$rank][] = $text;
                }
            }
            foreach ($perPage as $texts) {
                if (count($texts) === count($pages)) {
                    yield implode("\n", $texts);
                }
            }
        } catch (\Throwable) {
            return;
        } finally {
            if ($tempDir !== null) {
                $this->cleanup($tempDir);
            }
        }
    }

    /** Vrai quand le PDF porte son texte (facture, ticket recu par courriel): il se lit sans image. */
    public function hasNativeText(string $filePath): bool
    {
        return mb_strlen(trim($this->extractNativeText($filePath))) >= self::MIN_NATIVE_TEXT_LENGTH;
    }

    /**
     * Convertit les pages d'un PDF en images le temps d'un traitement, puis les supprime.
     *
     * Par defaut toutes les pages, a la resolution de la lecture optique. Pour un simple affichage, une
     * resolution plus basse et une seule page suffisent: la conversion est alors bien plus rapide, et l'image
     * d'un long ticket numerique reste assez petite pour etre ouverte en memoire.
     *
     * @template T
     * @param callable(string[]): T $callback recoit les chemins des images des pages, dans l'ordre
     * @param int|null $resolution points par pouce (null: celle de la lecture optique)
     * @param int|null $onlyPage numero de la seule page a convertir (1 = premiere); le callback ne recoit alors qu'elle
     * @return T
     */
    public function withPageImages(string $filePath, callable $callback, ?int $resolution = null, ?int $onlyPage = null): mixed
    {
        if (trim($this->ghostscriptBinaryPath) === '') {
            throw new \RuntimeException("Ghostscript n'est pas installé : ce PDF ne peut pas être converti en image.");
        }
        [$tempDir, $pages] = $this->rasterize($filePath, $resolution ?? self::RASTER_RESOLUTION, $onlyPage);
        try {
            return $callback($pages);
        } finally {
            $this->cleanup($tempDir);
        }
    }

    private function extractViaOcr(string $filePath): string
    {
        if (trim($this->ghostscriptBinaryPath) === '') {
            throw new \RuntimeException(
                "Ce PDF ne contient pas de texte lisible directement (c'est sans doute un ticket scanné) et " .
                "Ghostscript n'est pas installé sur ce serveur pour le convertir en image. " .
                "Installez Ghostscript et renseignez GHOSTSCRIPT_BINARY_PATH, ou importez le ticket en photo."
            );
        }

        $tempDir = null;
        try {
            [$tempDir, $pages] = $this->rasterize($filePath);
            $text = [];
            foreach ($pages as $pagePath) {
                $text[] = $this->imageExtractor->extract($pagePath);
            }

            return implode("\n", $text);
        } finally {
            if ($tempDir !== null) {
                $this->cleanup($tempDir);
            }
        }
    }

    /**
     * Convertit chaque page du PDF en image.
     *
     * @return array{0:string, 1:string[]} dossier temporaire et images des pages, dans l'ordre
     */
    private function rasterize(string $filePath, int $resolution = self::RASTER_RESOLUTION, ?int $onlyPage = null): array
    {
        $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'course_pdf_' . bin2hex(random_bytes(8));
        if (!mkdir($tempDir) && !is_dir($tempDir)) {
            throw new \RuntimeException("Impossible de créer un dossier temporaire pour convertir ce PDF.");
        }

        try {
            $outputPattern = $tempDir . DIRECTORY_SEPARATOR . 'page_%03d.png';
            $process = new Process([
                $this->ghostscriptBinaryPath,
                '-q',
                '-dQUIET',
                '-dSAFER',
                '-dBATCH',
                '-dNOPAUSE',
                '-dNOPROMPT',
                '-sDEVICE=png16m',
                '-r' . max(36, $resolution),
                ...($onlyPage !== null ? ['-dFirstPage=' . max(1, $onlyPage), '-dLastPage=' . max(1, $onlyPage)] : []),
                '-sOutputFile=' . $outputPattern,
                $filePath,
            ]);
            // Ghostscript a besoin de TEMP/TMP pour son propre fichier de travail interne ; certains
            // contextes serveur (ex: process Apache lance manuellement, sans session utilisateur normale)
            // n'ont pas ces variables definies, ce qui fait echouer Ghostscript des le demarrage. On les
            // force explicitement plutot que de dependre de l'environnement du process parent.
            // 60 secondes ne suffisent pas toujours a une petite machine pour un PDF de
            // quelques pages a 300 points par pouce.
            $process->setTimeout(self::RASTER_TIMEOUT);
            try {
                $process->run(null, ['TEMP' => sys_get_temp_dir(), 'TMP' => sys_get_temp_dir()]);
            } catch (ProcessTimedOutException) {
                // Le message d'origine recopie toute la ligne de commande: il n'a rien a faire a l'ecran.
                throw new \RuntimeException(sprintf('La conversion de ce PDF en image par Ghostscript a dépassé %d secondes et a été arrêtée. Importez le ticket en photo, ou un PDF de moins de pages.', self::RASTER_TIMEOUT));
            }

            if (!$process->isSuccessful()) {
                throw new \RuntimeException(sprintf(
                    "Ce PDF ne contient pas de texte lisible directement (c'est sans doute un ticket scanné) et " .
                    "sa conversion en image par Ghostscript a échoué. Vérifiez l'installation de " .
                    "Ghostscript (réglage GHOSTSCRIPT_BINARY_PATH), ou importez le ticket en photo. Erreur : %s",
                    // Premiere ligne seulement, sans le chemin du programme: le reste n'a rien a faire a l'ecran.
                    mb_substr(trim((string) strtok(trim($process->getErrorOutput()) ?: trim($process->getOutput()), "\r\n")), 0, 200)
                ));
            }

            $pages = glob($tempDir . DIRECTORY_SEPARATOR . 'page_*.png') ?: [];
            sort($pages);
            if ($pages === []) {
                throw new \RuntimeException("La conversion Ghostscript n'a produit aucune page image pour ce PDF.");
            }

            return [$tempDir, $pages];
        } catch (\Throwable $e) {
            $this->cleanup($tempDir);

            throw $e;
        }
    }

    private function cleanup(string $tempDir): void
    {
        foreach (glob($tempDir . DIRECTORY_SEPARATOR . '*.png') ?: [] as $leftover) {
            @unlink($leftover);
        }
        @rmdir($tempDir);
    }
}
