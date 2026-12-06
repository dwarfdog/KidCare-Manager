<?php

namespace App\Service\Course;

use App\Entity\CoursePicture;
use App\Entity\User;
use App\Repository\CoursePictureRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Images gardees dans la base: photo d'un produit envoyee par l'utilisateur, logo d'une enseigne.
 * Toute image est decodee puis reecrite reduite (480 px pour une photo, 160 px pour un logo): rien de
 * ce que contenait le fichier d'origine (donnees de prise de vue, position) n'est garde.
 */
final class CoursePictureService
{
    public const PHOTO_SIZE = 480;
    public const LOGO_SIZE = 160;
    private const MAX_UPLOAD = 12_000_000;

    public function __construct(
        private readonly CoursePictureRepository $pictures,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws \InvalidArgumentException avec un message a montrer a l'utilisateur
     */
    public function fromUpload(User $user, UploadedFile $file, int $size = self::PHOTO_SIZE, bool $keepTransparency = false): CoursePicture
    {
        if (!$file->isValid()) {
            throw new \InvalidArgumentException('Le fichier n\'a pas pu être envoyé : réessayez avec une image plus légère.');
        }
        if ($file->getSize() > self::MAX_UPLOAD) {
            throw new \InvalidArgumentException('Cette image dépasse 12 Mo : choisissez-en une plus légère.');
        }

        return $this->fromBinary($user, (string) file_get_contents($file->getPathname()), CoursePicture::SOURCE_UPLOAD, null, $size, $keepTransparency);
    }

    /**
     * @throws \InvalidArgumentException quand le contenu n'est pas une image lisible
     */
    public function fromBinary(User $user, string $binary, string $source, ?string $sourceUrl, int $size, bool $keepTransparency): CoursePicture
    {
        if (!function_exists('imagecreatefromstring')) {
            throw new \InvalidArgumentException('Le serveur ne sait pas traiter les images (extension GD de PHP absente).');
        }
        $info = @getimagesizefromstring($binary);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
            throw new \InvalidArgumentException('Ce fichier n\'est pas une image JPEG, PNG, WebP ou GIF.');
        }
        // Trop de points, ou plus que la memoire permise a PHP n'en peut ouvrir: refusee ici, avant
        // l'erreur fatale (une image de 56 millions de points pese 180 Ko en fichier et 280 Mo ouverte).
        if ($info[0] * $info[1] > 60_000_000 || !CourseReceiptFilePreparer::fitsInMemory($binary)) {
            throw new \InvalidArgumentException('Cette image est trop grande pour être traitée.');
        }
        $image = @imagecreatefromstring($binary);
        if ($image === false) {
            throw new \InvalidArgumentException('Cette image n\'a pas pu être lue.');
        }
        $image = $this->upright($image, $binary, $info[2]);
        $width = imagesx($image);
        $height = imagesy($image);
        $ratio = min(1.0, $size / max($width, $height));
        $newWidth = max(1, (int) round($width * $ratio));
        $newHeight = max(1, (int) round($height * $ratio));

        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        if ($canvas === false) {
            throw new \InvalidArgumentException('Cette image n\'a pas pu être traitée.');
        }
        if ($keepTransparency) {
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 255, 255, 255, 127));
        } else {
            imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        }
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        ob_start();
        $keepTransparency ? imagepng($canvas, null, 9) : imagejpeg($canvas, null, 84);
        $output = (string) ob_get_clean();

        $picture = (new CoursePicture())
            ->setUser($user)
            ->setMime($keepTransparency ? 'image/png' : 'image/jpeg')
            ->setBinary($output)
            ->setSize($newWidth, $newHeight)
            ->setSource($source)
            ->setSourceUrl($sourceUrl);
        $this->entityManager->persist($picture);

        return $picture;
    }

    /** Supprime l'image designee, si elle existe (remplacement ou retrait d'une photo). */
    public function remove(User $user, ?string $ref): void
    {
        $picture = $ref !== null ? $this->pictures->findOneForUserByPublicId($user, $ref) : null;
        if ($picture !== null) {
            $this->entityManager->remove($picture);
        }
    }

    /** Une photo de telephone est souvent enregistree couchee, avec son sens indique a part: on la redresse. */
    private function upright(\GdImage $image, string $binary, int $type): \GdImage
    {
        if ($type !== IMAGETYPE_JPEG || !function_exists('exif_read_data')) {
            return $image;
        }
        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($binary));
        $angle = [3 => 180, 6 => -90, 8 => 90][(int) ($exif['Orientation'] ?? 1)] ?? 0;
        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);

        return $rotated !== false ? $rotated : $image;
    }
}
