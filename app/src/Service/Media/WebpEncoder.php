<?php
declare(strict_types=1);

namespace App\Service\Media;

use Symfony\Component\HttpFoundation\File\UploadedFile;

final class WebpEncoder
{
    /** Le décodage suivi du réencodage conserve les pixels seuls. */
    public static function encode(UploadedFile $file, int $maxBytes, int $maxPixels): string
    {
        if (!$file->isValid() || $file->getSize() > $maxBytes) {
            throw new \DomainException('Image trop volumineuse ou transfert incomplet.');
        }
        $size = @getimagesize($file->getPathname());
        if (!$size || !in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
            throw new \DomainException('Choisissez une image PNG, JPEG ou WebP.');
        }
        if ($size[0] * $size[1] > $maxPixels || max($size[0], $size[1]) > 16383) {
            throw new \DomainException('Les dimensions de cette image sont trop grandes.');
        }
        $bitmap = @imagecreatefromstring(file_get_contents($file->getPathname()));
        if (!$bitmap) {
            throw new \DomainException('Image illisible.');
        }
        if (!imageistruecolor($bitmap)) {
            imagepalettetotruecolor($bitmap);
        }
        ob_start();
        try {
            if (!imagewebp($bitmap, null, 85) || ob_get_length() === 0) {
                throw new \DomainException('La conversion de l’image a échoué.');
            }
            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
