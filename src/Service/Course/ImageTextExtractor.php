<?php

namespace App\Service\Course;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Lecture optique locale par le binaire Tesseract (aucun appel exterieur).
 *
 * Le binaire et les langues (tesseract-ocr-fra, tesseract-ocr-deu pour les tickets allemands) doivent etre installes
 * sur la machine; voir TESSERACT_BINARY_PATH / TESSERACT_LANGUAGES.
 *
 * Lectures de rechange (voir alternatives()): un long ticket scanne en plusieurs morceaux poses cote a
 * cote est relu en entier (le second morceau peut n'etre que la colonne des montants), puis colonne par
 * colonne (sinon Tesseract lit les morceaux en travers et melange leurs lignes), puis l'image est relue adoucie, ce
 * qui aide sur les impressions claires ou a gros points.
 */
final class ImageTextExtractor implements CourseTextExtractorInterface, CourseAlternativeTextExtractorInterface
{
    private const SUPPORTED_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp', 'image/tiff'];
    private const SUPPORTED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'tif', 'tiff'];

    /** Duree maximale d'une lecture par Tesseract, en secondes. */
    private const OCR_TIMEOUT = 120;

    /** @var string[]|null */
    private ?array $languages = null;

    /** @var string[]|false|null langues installees sur la machine; false: liste illisible; null: pas encore lue */
    private array|false|null $installed = null;

    /** Langues imposees pour un essai (jeu de tickets de reference), a la place de TESSERACT_LANGUAGES. */
    private ?string $languagesOverride = null;

    /** @var array{path: string, cut: bool}|null derniere image lue par extract(), et si elle l'a ete en deux morceaux */
    private ?array $lastExtract = null;

    public function __construct(
        private readonly string $tesseractBinaryPath,
        private readonly string $tesseractLanguages,
    ) {
    }

    public function supports(string $mimeType, string $extension): bool
    {
        return in_array($mimeType, self::SUPPORTED_MIME_TYPES, true)
            || in_array(strtolower($extension), self::SUPPORTED_EXTENSIONS, true);
    }

    public function extract(string $filePath): string
    {
        // Un long ticket coupe en deux morceaux poses cote a cote se lit morceau par morceau, le debut
        // (a gauche) puis la suite (a droite): lue d'un trait, l'image melangerait leurs lignes.
        $pieces = $this->pieces($filePath);
        $this->lastExtract = ['path' => $filePath, 'cut' => $pieces !== []];
        if ($pieces !== []) {
            try {
                return implode("\n", array_map(fn (string $path): string => $this->read($path), $pieces));
            } finally {
                foreach ($pieces as $path) {
                    @unlink($path);
                }
            }
        }

        return $this->read($filePath);
    }

    public function alternatives(string $filePath): iterable
    {
        // L'image a ete lue en deux morceaux: lue d'un trait, elle rend ses montants quand le second « morceau » n'etait
        // que leur colonne, loin de libelles courts. La coupe de extract() fait foi: refaite, elle pourrait manquer de memoire.
        if ($this->lastExtract !== null && $this->lastExtract['path'] === $filePath) {
            $cut = $this->lastExtract['cut'];
        } else {
            $pieces = $this->pieces($filePath);
            array_map('unlink', $pieces);
            $cut = $pieces !== [];
        }
        if ($cut) {
            yield $this->read($filePath);
        }

        $columns = CourseReceiptColumnSplitter::columns($filePath);
        if ($columns !== []) {
            try {
                yield implode("\n", array_map(fn (string $path): string => $this->read($path), $columns));
            } finally {
                foreach ($columns as $path) {
                    @unlink($path);
                }
            }
        }

        $softened = CourseReceiptColumnSplitter::softened($filePath);
        if ($softened !== null) {
            try {
                yield $this->read($softened);
            } finally {
                @unlink($softened);
            }
        }
    }

    /**
     * Morceaux d'un long ticket coupe en deux et scanne sur une seule feuille, le debut a gauche et la suite a droite:
     * un fichier temporaire par morceau, dans l'ordre de lecture.
     *
     * Tableau vide quand l'image ne montre qu'un seul morceau. Les fichiers sont a supprimer par l'appelant.
     *
     * @return string[]
     */
    public function pieces(string $filePath): array
    {
        return array_column($this->piecesWithOffsets($filePath), 'path');
    }

    /**
     * Les memes morceaux, avec leur decalage horizontal dans l'image d'origine: sert a replacer sur l'image
     * entiere la position des lignes lues morceau par morceau (App\Service\Course\CourseReceiptViewer).
     *
     * @return list<array{path: string, left: int}>
     */
    public function piecesWithOffsets(string $filePath): array
    {
        $columns = CourseReceiptColumnSplitter::columnParts($filePath);
        // Deux morceaux d'un ticket occupent chacun une bonne part de la feuille. Un decoupage en
        // bandes etroites vient d'un ticket seul, imprime clair, dont une marge interieure parait vide.
        $full = (int) (@getimagesize($filePath)[0] ?? 0);
        $wide = array_filter($columns, static fn (array $column): bool => $full > 0 && (int) (@getimagesize($column['path'])[0] ?? 0) >= 0.3 * $full);
        if (count($columns) !== 2 || count($wide) !== 2) {
            foreach ($columns as $column) {
                @unlink($column['path']);
            }

            return [];
        }

        return $columns;
    }

    private function read(string $filePath): string
    {
        try {
            // PSM 6 (bloc de texte uniforme): sans cela, Tesseract regroupe le texte par colonnes
            // (tous les libelles, puis tous les prix) des qu'un ticket a un grand espace entre le
            // libelle et le prix aligne a droite, ce qui casse la lecture ligne par ligne.
            $command = [$this->binary(), $filePath, 'stdout', '--psm', '6'];
            $languages = $this->languages();
            if ($languages !== []) {
                $command[] = '-l';
                $command[] = implode('+', $languages);
            }
            // Lance par Symfony Process comme lineBoxes(), pour avoir un vrai delai: un Tesseract bloque
            // est arrete au lieu de retenir la lecture (ou la demande) sans fin.
            $process = new Process($command);
            $process->setTimeout(self::OCR_TIMEOUT);
            $process->run();
            if (!$process->isSuccessful()) {
                throw new \RuntimeException(trim($process->getErrorOutput()) ?: trim($process->getOutput()) ?: 'code de sortie ' . $process->getExitCode());
            }

            return trim($process->getOutput(), " \t\n\r\0\x0B\x0C");
        } catch (ProcessTimedOutException) {
            throw new CourseReadingException(sprintf("La lecture de l'image par Tesseract a dépassé %d secondes et a été arrêtée. Réessayez avec une photo plus nette ou plus petite.", self::OCR_TIMEOUT));
        } catch (\Throwable $e) {
            // L'erreur du programme (chemins, reglage TESSERACT_BINARY_PATH) reste attachee pour le journal, pas pour l'ecran.
            throw new CourseReadingException('Le serveur n\'a pas réussi à lire cette image (programme Tesseract).', 0, $e);
        }
    }

    /**
     * Lignes lues sur une image, avec leur position et, pour chaque mot, la confiance de Tesseract (0 a 100): sert a blanchir les lignes personnelles avant
     * d'envoyer l'image a un service exterieur (App\Service\Course\Ai\CourseReceiptImageMasker).
     *
     * @return list<array{text:string, left:int, top:int, right:int, bottom:int, words:list<array{left:int, top:int, right:int, bottom:int, text:string, confidence:float}>}>
     */
    public function lineBoxes(string $imagePath): array
    {
        $command = [$this->binary(), $imagePath, 'stdout', '--psm', '6'];
        $languages = $this->languages();
        if ($languages !== []) {
            $command[] = '-l';
            $command[] = implode('+', $languages);
        }
        $command[] = 'tsv';
        $process = new Process($command);
        $process->setTimeout(self::OCR_TIMEOUT);
        $process->run();
        if (!$process->isSuccessful()) {
            // Premiere ligne seulement: la suite de la sortie d'erreur recopie des chemins du serveur.
            throw new \RuntimeException('La position des lignes n\'a pas pu être lue par Tesseract : ' . mb_substr(trim((string) strtok(trim($process->getErrorOutput()), "\r\n")), 0, 200));
        }

        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', $process->getOutput()) ?: [] as $row) {
            $columns = explode("\t", $row);
            // Colonnes de la sortie de Tesseract: level, page, block, paragraph, line, word, left, top, width, height,
            // confidence, text.
            if (count($columns) < 12 || $columns[0] !== '5' || trim($columns[11]) === '') {
                continue;
            }
            $key = $columns[1] . '-' . $columns[2] . '-' . $columns[3] . '-' . $columns[4];
            $left = (int) $columns[6];
            $top = (int) $columns[7];
            $right = $left + (int) $columns[8];
            $bottom = $top + (int) $columns[9];
            $word = ['left' => $left, 'top' => $top, 'right' => $right, 'bottom' => $bottom];
            $reading = ['text' => trim($columns[11]), 'confidence' => (float) $columns[10]];
            if (!isset($lines[$key])) {
                $lines[$key] = ['text' => $columns[11]] + $word + ['words' => [$word + $reading]];
                continue;
            }
            $lines[$key]['words'][] = $word + $reading;
            $lines[$key]['text'] .= ' ' . $columns[11];
            $lines[$key]['left'] = min($lines[$key]['left'], $left);
            $lines[$key]['top'] = min($lines[$key]['top'], $top);
            $lines[$key]['right'] = max($lines[$key]['right'], $right);
            $lines[$key]['bottom'] = max($lines[$key]['bottom'], $bottom);
        }

        return array_values($lines);
    }

    /**
     * Mots lus sur une image avec leur place et leur hauteur, dans une langue donnee par l'appelant (etiquette de
     * rayon: la langue suit le pays du magasin, sans toucher a TESSERACT_LANGUAGES, qui sert aux tickets).
     *
     * @param list<string> $options reglages de plus passes a Tesseract
     *
     * @return list<array{text: string, left: int, top: int, width: int, height: int, line: string}>
     *
     * @throws \RuntimeException avec une phrase a montrer telle quelle
     */
    public function words(string $imagePath, string $language, int $mode = 6, array $options = [], int $timeout = 60): array
    {
        $installed = $this->installedLanguages();
        if ($installed !== null && !in_array($language, $installed, true)) {
            throw new CourseReadingException(sprintf('La lecture %s n\'est pas installée sur le serveur (paquet tesseract-ocr-%s) : tapez le prix à la main.', ['fra' => 'du français', 'deu' => 'de l\'allemand'][$language] ?? 'dans cette langue', $language));
        }
        try {
            $process = new Process([$this->binary(), $imagePath, 'stdout', '--psm', (string) $mode, '-l', $language, ...$options, 'tsv']);
            $process->setTimeout($timeout);
            $process->run();
        } catch (ProcessTimedOutException) {
            throw new CourseReadingException('La lecture de l\'étiquette a pris trop de temps et a été arrêtée : tapez le prix à la main.');
        } catch (\Throwable $exception) {
            throw new CourseReadingException('La lecture des étiquettes ne fonctionne pas sur le serveur (programme Tesseract) : tapez le prix à la main.', 0, $exception);
        }
        if (!$process->isSuccessful()) {
            // La raison donnee par Tesseract va au journal du serveur, pas a l'ecran.
            throw new CourseReadingException('La lecture des étiquettes ne fonctionne pas sur le serveur (programme Tesseract) : tapez le prix à la main.', 0, new \RuntimeException('code ' . $process->getExitCode() . ' : ' . mb_substr(trim($process->getErrorOutput()), 0, 500)));
        }
        $words = [];
        foreach (preg_split('/\r\n|\r|\n/', $process->getOutput()) ?: [] as $row) {
            // Colonnes de la sortie de Tesseract: level, page, block, paragraph, line, word, left, top, width, height,
            // confidence, text.
            $columns = explode("\t", $row);
            if (count($columns) >= 12 && $columns[0] === '5' && trim($columns[11]) !== '') {
                $words[] = ['text' => trim($columns[11]), 'left' => (int) $columns[6], 'top' => (int) $columns[7], 'width' => (int) $columns[8], 'height' => (int) $columns[9], 'line' => implode('-', array_slice($columns, 1, 4))];
            }
        }

        return $words;
    }

    /** @return string[]|null langues installees sur la machine, null quand la liste ne se lit pas */
    private function installedLanguages(): ?array
    {
        if ($this->installed === null) {
            $this->installed = false;
            try {
                $process = new Process([$this->binary(), '--list-langs']);
                $process->setTimeout(10);
                $process->run();
                // La premiere ligne (« List of available languages in ... ») porte des espaces: elle est ecartee.
                $this->installed = array_values(array_filter(
                    array_map('trim', preg_split('/\r\n|\r|\n/', $process->getOutput() . "\n" . $process->getErrorOutput()) ?: []),
                    static fn (string $line): bool => preg_match('/^[A-Za-z0-9_\/-]+$/', $line) === 1
                )) ?: false;
            } catch (\Throwable) {
                // Liste illisible: la lecture se fait avec les langues demandees.
            }
        }

        return $this->installed === false ? null : $this->installed;
    }

    private function binary(): string
    {
        return $this->tesseractBinaryPath !== '' ? $this->tesseractBinaryPath : 'tesseract';
    }

    /**
     * Langues de lecture: celles de TESSERACT_LANGUAGES qui sont vraiment installees.
     *
     * La ligne de configuration fait foi: aucune langue n'est ajoutee d'office. Sans liste lisible des langues
     * installees, la configuration est gardee telle quelle.
     *
     * @return string[]
     */
    public function languages(): array
    {
        if ($this->languages !== null) {
            return $this->languages;
        }

        return $this->languages = self::resolveLanguages($this->languagesOverride ?? $this->tesseractLanguages, $this->installedLanguages());
    }

    /**
     * Lit avec d'autres langues que celles de la configuration, le temps d'un essai (null: retour a la configuration).
     *
     * Sert a mesurer une combinaison de langues sur le jeu de tickets de reference.
     */
    public function useLanguages(?string $configured): void
    {
        $this->languagesOverride = $configured !== null && trim($configured) !== '' ? $configured : null;
        $this->languages = null;
    }

    /**
     * Choisit les langues passees a Tesseract.
     *
     * La configuration les separe par une virgule, un « + », un point-virgule ou un espace (« fra,deu », « fra+deu »).
     * Une langue ecrite mais absente de la machine est ecartee, sinon Tesseract refuse toute la lecture. L'ordre de la
     * configuration est garde.
     *
     * @param string[]|null $installed langues installees, null ou vide quand la liste n'a pas pu etre lue
     *
     * @return string[]
     */
    public static function resolveLanguages(string $configured, ?array $installed): array
    {
        $wanted = array_values(array_unique(array_filter(
            preg_split('/[+,;\s]+/', strtolower(trim($configured))) ?: [],
            static fn (string $language): bool => $language !== ''
        )));
        if ($installed === null || $installed === [] || $wanted === []) {
            return $wanted;
        }
        $kept = array_values(array_filter($wanted, static fn (string $language): bool => in_array($language, $installed, true)));

        // Aucune langue demandee n'est installee: la configuration est rendue telle quelle, pour que
        // l'erreur de Tesseract nomme la langue manquante au lieu de lire en silence dans une autre langue.
        return $kept !== [] ? $kept : $wanted;
    }
}
