<?php

namespace App\Service\Course;

use Symfony\Component\Process\Process;

/**
 * Prepare le fichier d'un ticket: une photo HEIC (iPhone) est convertie en JPEG pour pouvoir etre
 * lue, et une image est ramenee a une version legere (gris, petit cote et nombre de points bornes, voir light())
 * pour etre gardee sans faire grossir le dossier des fichiers des tickets (voir CourseAttachmentStorage).
 */
final class CourseReceiptFilePreparer
{
    private const HEIC_EXTENSIONS = ['heic', 'heif'];
    private const HEIC_MIME_TYPES = ['image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence'];
    private const HEIC_BRANDS = ['heic', 'heix', 'heim', 'heis', 'hevc', 'hevx', 'hevm', 'hevs', 'mif1', 'msf1'];
    /** Petit cote de la version legere, en points: la largeur d'un ticket en hauteur. */
    private const LIGHT_SHORT_SIDE = 1500;
    /** Points de la version legere, au plus. */
    private const LIGHT_MAX_PIXELS = 16_000_000;
    private const LIGHT_QUALITY = 80;
    /** Cote d'une image que Tesseract sait ouvrir, en points, au plus. */
    private const READ_MAX_SIDE = 32767;
    /** Tailles, en points, essayees l'une apres l'autre pour une photo trop grande pour la memoire, avant de la remettre a l'endroit. */
    private const UPRIGHT_REDUCED_PIXELS = [8_000_000, 4_000_000];
    private const UPRIGHT_QUALITY = 92;
    /** Debuts des remarques qui tiennent au fichier: une nouvelle lecture ne les retire pas (isPhotoNote()). */
    private const NOT_TURNED = 'Cette photo est enregistrée couchée ou à l\'envers, et le serveur n\'a pas pu la remettre à l\'endroit : ';
    private const NOT_MIRRORED = 'Cette photo est enregistrée en miroir, et le serveur n\'a pas pu la remettre à l\'endroit : ';
    private const REDUCED = 'Photo envoyée « Sans retouche », mais réduite par le serveur : ';
    /**
     * Ce qui remet une photo a l'endroit, selon l'orientation EXIF: un angle dans le sens inverse des aiguilles d'une montre,
     * puis un retournement.
     */
    private const UPRIGHT = [
        2 => [0, IMG_FLIP_HORIZONTAL], 3 => [180, null], 4 => [0, IMG_FLIP_VERTICAL], 5 => [90, IMG_FLIP_VERTICAL],
        6 => [-90, null], 7 => [-90, IMG_FLIP_VERTICAL], 8 => [90, null],
    ];
    /** Memoire laissee libre a cote d'une image ouverte en plus, en octets. */
    private const MARGIN = 12 * 1024 * 1024;
    private const LIGHT_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp'];

    /**
     * Vrai si l'image peut etre ouverte sans depasser la memoire permise a PHP.
     *
     * Une photo de telephone de plusieurs dizaines de millions de points arreterait sinon net la lecture (erreur
     * fatale), et le ticket resterait « Lecture en cours ». Quand elle ne tient pas, les traitements de confort
     * (version legere, decoupe en colonnes) sont sautes, et le masquage travaille sur une copie reduite; la lecture optique, elle, se fait hors de PHP.
     */
    public static function fitsInMemory(string $content): bool
    {
        $size = @getimagesizefromstring($content);
        $limit = self::memoryLimit();
        if ($size === false || $limit <= 0) {
            // Format que PHP ne mesure pas, ou memoire sans plafond: rien a prevoir ici.
            return true;
        }

        self::freeMemory();
        // Cinq octets par point une fois l'image ouverte, autant pour sa copie de travail, et une marge fixe; davantage
        // pour une image etroite et haute (voir imageBytes()).
        return memory_get_usage(true) + max($size[0] * $size[1] * 10, 2 * self::imageBytes($size[0], $size[1])) + 16 * 1024 * 1024 <= $limit;
    }

    /** Memoire que PHP peut encore prendre, en octets; null quand elle n'a pas de plafond. */
    public static function freeRoom(): ?int
    {
        $limit = self::memoryLimit();
        self::freeMemory();

        return $limit > 0 ? max(0, $limit - memory_get_usage(true) - self::MARGIN) : null;
    }

    /** Vrai si une image de cette taille peut etre creee en plus de ce qui est deja ouvert. */
    public static function hasRoomFor(int $width, int $height, int $copies = 1): bool
    {
        $room = self::freeRoom();

        return $room === null || $copies * self::imageBytes($width, $height) <= $room;
    }

    /** Vrai si une image de cette taille peut etre ouverte, puis tournee d'un quart de tour. */
    private static function hasRoomToTurn(int $width, int $height): bool
    {
        $room = self::freeRoom();

        return $room === null || self::imageBytes($width, $height) + self::imageBytes($height, $width) <= $room;
    }

    /**
     * PHP garde pour lui les blocs qu'un traitement vient de liberer, et memory_get_usage(true) les compte encore: sans les
     * rendre, une image qui tenait en memoire serait refusee juste apres une premiere ouverture.
     */
    private static function freeMemory(): void
    {
        gc_mem_caches();
    }

    /**
     * Memoire de PHP occupee par une image ouverte, en octets: quatre par point, par ligne de points. Avec la
     * bibliotheque GD livree avec PHP, une ligne de plus de 3 Ko occupe un nombre entier de pages de 4 Ko.
     */
    public static function imageBytes(int $width, int $height): int
    {
        $row = $width * 4;
        if ($row > 3072 && defined('GD_BUNDLED') && GD_BUNDLED === 1) {
            $row = (int) ceil($row / 4096) * 4096;
        }

        return $row * $height;
    }

    /**
     * Copie reduite d'une image trop grande pour etre traitee telle quelle, sur fond blanc, dans un fichier PNG a supprimer
     * par l'appelant.
     *
     * Null quand l'image ne s'ouvre pas, ou quand meme sa seule ouverture depasse la memoire permise a PHP.
     */
    public static function reducedCopy(string $content, int $maxPixels): ?string
    {
        $size = @getimagesizefromstring($content);
        $limit = self::memoryLimit();
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            return null;
        }
        // Un JPEG s'ouvre ligne par ligne, a un peu plus de quatre octets par point; les autres formats passent par une
        // copie entiere. L'image d'arrivee et une marge s'y ajoutent.
        $ratio = min(1, sqrt($maxPixels / ($size[0] * $size[1])));
        $opened = max($size[0] * $size[1] * 4.2, self::imageBytes($size[0], $size[1]));
        $needed = ($size[2] === IMAGETYPE_JPEG ? $opened : max($size[0] * $size[1] * 10, $opened + $size[0] * $size[1] * 4))
            + max($maxPixels * 4.2, self::imageBytes(max(1, (int) ($size[0] * $ratio)), max(1, (int) ($size[1] * $ratio)))) + 32 * 1024 * 1024;
        self::freeMemory();
        if ($limit > 0 && memory_get_usage(true) + $needed > $limit) {
            return null;
        }
        $image = @imagecreatefromstring($content);
        if ($image === false) {
            return null;
        }
        $width = max(1, (int) ($size[0] * $ratio));
        $height = max(1, (int) ($size[1] * $ratio));
        $small = imagecreatetruecolor($width, $height);
        $path = $small !== false ? @tempnam(sys_get_temp_dir(), 'course_reduit_') : false;
        if ($small === false || $path === false) {
            return null;
        }
        imagefilledrectangle($small, 0, 0, imagesx($small) - 1, imagesy($small) - 1, (int) imagecolorallocate($small, 255, 255, 255));
        if (!imagecopyresampled($small, $image, 0, 0, 0, 0, $width, $height, $size[0], $size[1]) || !imagepng($small, $path, 1)) {
            @unlink($path);

            return null;
        }

        return $path;
    }

    /**
     * L'image ouverte, remise a l'endroit quand l'appareil photo l'a enregistree couchee ou a l'envers et a indique son
     * sens a part (orientation EXIF d'un JPEG), miroir compris. Sans indication, ou sans la memoire d'une seconde image,
     * l'image est rendue telle quelle.
     */
    public static function upright(\GdImage $image, string $content): \GdImage
    {
        $move = self::uprightMove($content);

        return ($move !== null ? self::moved($image, $move) : null) ?? $image;
    }

    /**
     * L'image tournee puis retournee; null quand la memoire ne permet pas de la tourner.
     *
     * @param array{int, int|null} $move voir UPRIGHT
     */
    private static function moved(\GdImage $image, array $move): ?\GdImage
    {
        [$angle, $flip] = $move;
        [$width, $height] = $angle % 180 === 0 ? [imagesx($image), imagesy($image)] : [imagesy($image), imagesx($image)];
        if ($angle !== 0) {
            $turned = self::hasRoomFor($width, $height) ? imagerotate($image, $angle, 0) : false;
            if ($turned === false) {
                return null;
            }
            $image = $turned;
        }

        return $flip === null || imageflip($image, $flip) ? $image : null;
    }

    /**
     * Copie a l'endroit d'un JPEG enregistre couche ou a l'envers, dans un fichier a supprimer par l'appelant.
     *
     * La lecture optique lit les points bruts du fichier, sans tenir compte de l'orientation indiquee a part: elle a
     * besoin de cette copie. Une photo trop grande pour la memoire permise a PHP est d'abord reduite. Null quand le
     * fichier est deja a l'endroit, ou ne s'ouvre pas.
     */
    public static function uprightCopy(string $path): ?string
    {
        $content = (string) @file_get_contents($path);
        $move = function_exists('imagecreatefromstring') ? self::uprightMove($content) : null;
        if ($move === null) {
            return null;
        }
        $reduced = null;
        $target = false;
        try {
            $size = @getimagesizefromstring($content);
            if (self::fitsInMemory($content) && ($size === false || self::hasRoomToTurn($size[0], $size[1]))) {
                $image = @imagecreatefromstring($content);
            } else {
                foreach (self::UPRIGHT_REDUCED_PIXELS as $pixels) {
                    $reduced ??= self::reducedCopy($content, $pixels);
                }
                $image = $reduced !== null ? @imagecreatefrompng($reduced) : false;
            }
            $turned = $image !== false ? self::moved($image, $move) : null;
            $target = $turned !== null ? @tempnam(sys_get_temp_dir(), 'course_droit_') : false;
            if ($turned === null || $target === false) {
                return null;
            }
            // L'extension est celle que les lecteurs reconnaissent; le fichier n'est lisible que par le compte du serveur.
            @unlink($target);
            $target .= '.jpg';
            if (@touch($target)) {
                @chmod($target, 0600);
            }
            if (!imagejpeg($turned, $target, self::UPRIGHT_QUALITY)) {
                @unlink($target);

                return null;
            }

            return $target;
        } finally {
            if ($reduced !== null) {
                @unlink($reduced);
            }
        }
    }

    /**
     * Remarque a laisser sur le ticket quand la remise a l'endroit n'a pas rendu la photo telle qu'annoncee: restee dans son
     * sens, ou reduite malgre « Sans retouche ». Null quand il n'y a rien a dire.
     *
     * @param string      $path    photo envoyee
     * @param string|null $upright copie rendue par uprightCopy()
     */
    public static function photoNote(string $path, ?string $upright, bool $asSent): ?string
    {
        $sent = @getimagesize($path);
        if ($upright === null) {
            $content = (string) @file_get_contents($path);
            $move = self::uprightMove($content);
            if ($move === null) {
                return null;
            }

            return ($move[1] === null ? self::NOT_TURNED : self::NOT_MIRRORED) . ($sent !== false && (!self::fitsInMemory($content) || !self::hasRoomToTurn($sent[0], $sent[1]))
                ? sprintf('elle est trop grande pour sa mémoire (%d × %d pixels)', $sent[0], $sent[1])
                : 'son fichier ne s\'ouvre pas') . '. Elle est gardée et lue dans ce sens. Envoyez-la de nouveau et appuyez sur « Valider » dans l\'écran de recadrage : votre appareil la remet à l\'endroit et la réduit.';
        }
        $kept = @getimagesize($upright);
        if (!$asSent || $sent === false || $kept === false || max($kept[0], $kept[1]) >= max($sent[0], $sent[1])) {
            return null;
        }

        $move = self::uprightMove((string) @file_get_contents($path));

        return self::REDUCED . sprintf(($move !== null && $move[1] !== null ? 'enregistrée en miroir' : 'enregistrée couchée ou à l\'envers') . ', elle était trop grande pour être remise à l\'endroit dans sa taille. Taille envoyée : %d × %d pixels. Taille gardée : %d × %d pixels.', $sent[0], $sent[1], $kept[0], $kept[1]);
    }

    /** Vrai pour une remarque de photoNote(). */
    public static function isPhotoNote(string $note): bool
    {
        return str_starts_with($note, self::NOT_TURNED) || str_starts_with($note, self::NOT_MIRRORED) || str_starts_with($note, self::REDUCED);
    }

    /**
     * Ce qui remet un JPEG a l'endroit; null quand il l'est deja.
     *
     * @return array{int, int|null}|null voir UPRIGHT
     */
    private static function uprightMove(string $content): ?array
    {
        if (!str_starts_with($content, "\xFF\xD8") || !function_exists('exif_read_data')) {
            return null;
        }
        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($content));

        return self::UPRIGHT[(int) ($exif['Orientation'] ?? 1)] ?? null;
    }

    /**
     * Echelle de la version legere, 1 au plus: petit cote et nombre de points bornes. Une image si haute que la seconde
     * borne retrecirait encore son petit cote garde sa taille: les montants s'y liraient moins bien.
     */
    private static function lightRatio(int $width, int $height): float
    {
        $side = min($width, $height);
        $wide = min(1.0, self::LIGHT_SHORT_SIDE / $side);
        $ratio = min($wide, sqrt(self::LIGHT_MAX_PIXELS / ($width * $height)));

        return $ratio < 0.9 * $wide ? $wide : $ratio;
    }

    /** Vrai quand le fichier d'une image s'arrete avant la fin que son format impose. */
    public static function isIncomplete(string $content): bool
    {
        return match (true) {
            // La marque de fin doit suivre le dernier debut d'image: une vignette porte aussi la sienne.
            str_starts_with($content, "\xFF\xD8") => (int) strrpos($content, "\xFF\xD9") <= (int) strrpos($content, "\xFF\xDA"),
            str_starts_with($content, "\x89PNG") => !str_contains($content, 'IEND'),
            str_starts_with($content, 'GIF8') => !str_ends_with(rtrim($content, "\0"), ';'),
            str_starts_with($content, 'RIFF') => strlen($content) < 12 || (int) (unpack('V', substr($content, 4, 4))[1] ?? 0) + 8 > strlen($content),
            str_starts_with($content, 'BM') => strlen($content) < 6 || (int) (unpack('V', substr($content, 2, 4))[1] ?? 0) > strlen($content),
            default => false,
        };
    }

    /** Refus d'une image que la lecture optique ne sait pas ouvrir, trop haute ou trop large; null quand elle convient. */
    public static function sizeRefusal(string $path): ?string
    {
        $size = @getimagesize($path);
        if ($size === false || max($size[0], $size[1]) <= self::READ_MAX_SIDE) {
            return null;
        }

        return sprintf('Cette image fait %d × %d pixels : la lecture optique s\'arrête à %d pixels de côté. Envoyez plutôt le ticket en PDF.', $size[0], $size[1], self::READ_MAX_SIDE);
    }

    /** Vrai quand le contenu commence comme une image d'un format que GD sait ouvrir. */
    public static function isKnownImage(string $content): bool
    {
        return preg_match('/^(?:\xFF\xD8|\x89PNG|GIF8|RIFF.{4}WEBP|BM)/s', $content) === 1;
    }

    /** Plafond de memoire de PHP en octets, ou 0 quand il n'y en a pas. */
    private static function memoryLimit(): int
    {
        $raw = trim((string) ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') {
            return 0;
        }
        $value = (int) $raw;

        return match (strtolower(substr($raw, -1))) {
            'g' => $value * 1024 * 1024 * 1024,
            'm' => $value * 1024 * 1024,
            'k' => $value * 1024,
            default => $value,
        };
    }

    public function isHeic(string $mimeType, string $extension): bool
    {
        return in_array(strtolower($extension), self::HEIC_EXTENSIONS, true) || in_array($mimeType, self::HEIC_MIME_TYPES, true);
    }

    /**
     * Convertit une photo HEIC en JPEG avec l'outil present sur la machine (ImageMagick ou heif-convert).
     *
     * Renvoie le chemin du JPEG, a supprimer par l'appelant.
     */
    public function heicToJpeg(string $path): string
    {
        // Le format est verifie sur le contenu, pas sur le nom du fichier: seul un vrai HEIC part vers l'outil de conversion.
        $head = (string) @file_get_contents($path, false, null, 0, 12);
        if (strlen($head) < 12 || substr($head, 4, 4) !== 'ftyp' || !in_array(substr($head, 8, 4), self::HEIC_BRANDS, true)) {
            throw new CourseReadingException('Ce fichier porte l\'extension d\'une photo HEIC mais n\'en est pas une : il n\'a pas été lu.');
        }
        $target = @tempnam(sys_get_temp_dir(), 'course_heic_');
        if ($target === false) {
            throw new CourseReadingException('Impossible de créer un fichier temporaire pour convertir la photo.');
        }
        @unlink($target);
        $target .= '.jpg';

        // PHP nomme le fichier envoye sans extension: les outils reconnaissent le format a l'extension.
        $source = $path;
        $copied = false;
        if (!in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::HEIC_EXTENSIONS, true)) {
            $source = $target . '.heic';
            $copied = @copy($path, $source);
            if (!$copied) {
                throw new CourseReadingException('Impossible de préparer la photo HEIC pour sa conversion.');
            }
        }

        try {
            foreach ([['magick', $source, $target], ['convert', $source, $target], ['heif-convert', $source, $target]] as $command) {
                try {
                    $process = new Process($command);
                    $process->setTimeout(60);
                    $process->run();
                    if ($process->isSuccessful() && is_file($target) && filesize($target) > 0) {
                        return $target;
                    }
                } catch (\Throwable) {
                    // Outil absent: le suivant est essaye.
                }
            }
        } finally {
            if ($copied) {
                @unlink($source);
            }
        }
        @unlink($target);

        throw new CourseReadingException("Cette photo est au format HEIC (iPhone), que le serveur ne sait pas convertir. Réglez l'appareil photo sur « Le plus compatible » pour obtenir des JPEG.");
    }

    /**
     * Version legere d'une image, a garder a la place de l'original.
     *
     * La hauteur seule n'est jamais bornee: ramener un long ticket a une hauteur fixe retrecit aussi sa largeur, et ses
     * lignes ne se lisent plus. Meme regle dans le navigateur (assets/lib/image.js, receiptSize()).
     *
     * Null quand le fichier n'est pas une image qui se reduit (PDF, texte, tableur), ou sans l'extension GD: il est
     * alors garde tel quel.
     *
     * @return array{content:string, mimeType:string}|null
     */
    public function light(string $path, string $mimeType): ?array
    {
        if (!in_array($mimeType, self::LIGHT_MIME_TYPES, true) || !function_exists('imagecreatefromstring')) {
            return null;
        }
        $content = @file_get_contents($path);
        $image = $content !== false && self::fitsInMemory($content) ? @imagecreatefromstring($content) : false;
        if ($image === false) {
            return null;
        }
        $turned = self::upright($image, (string) $content);
        // Une image seulement retournee l'est sur place.
        $wasTurned = $turned !== $image || (self::uprightMove((string) $content)[0] ?? null) === 0;
        $image = $turned;

        try {
            $width = imagesx($image);
            $height = imagesy($image);
            $ratio = self::lightRatio($width, $height);
            if ($ratio < 1) {
                $scaled = imagescale($image, max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio)));
                if ($scaled !== false) {
                    imagedestroy($image);
                    $image = $scaled;
                }
            }
            // Fond blanc sous une image a transparence, puis passage en gris.
            $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
            if ($flat === false) {
                return null;
            }
            imagefilledrectangle($flat, 0, 0, imagesx($flat) - 1, imagesy($flat) - 1, (int) imagecolorallocate($flat, 255, 255, 255));
            imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
            imagefilter($flat, IMG_FILTER_GRAYSCALE);
            ob_start();
            imagejpeg($flat, null, self::LIGHT_QUALITY);
            $light = (string) ob_get_clean();
            imagedestroy($flat);

            // Une image deja petite et bien compressee n'est pas remplacee par une version plus lourde, sauf si elle etait couchee.
            return $light !== '' && ($wasTurned || strlen($light) < strlen((string) $content)) ? ['content' => $light, 'mimeType' => 'image/jpeg'] : null;
        } finally {
            imagedestroy($image);
        }
    }
}
