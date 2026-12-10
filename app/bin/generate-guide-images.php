<?php

declare(strict_types=1);

// Les vignettes du guide sont livrées comme fichiers statiques avec les originaux du catalogue.
$catalog = __DIR__.'/../public/images/catalog';
$previews = [];
foreach (['buildings', 'technologies', 'ships', 'defenses'] as $group) {
    $directory = $catalog.'/guide/'.$group;
    if (!is_dir($directory) && !mkdir($directory, 0755, true)) {
        throw new RuntimeException("Création impossible : $directory");
    }
    $originals = glob($catalog.'/'.$group.'/*__{basic,intermediate,superior}.webp', GLOB_BRACE);
    if (!$originals) {
        throw new RuntimeException("Aucune illustration source dans $catalog/$group");
    }
    foreach ($originals as $path) {
        $original = imagecreatefromwebp($path);
        if ($original === false) {
            throw new RuntimeException("Image illisible : $path");
        }
        $name = pathinfo($path, PATHINFO_FILENAME);
        $previews[$group.'/'.$name] = true;
        $widths = $group === 'buildings' && $name === 'lab__intermediate' ? [112, 336, 384, 768] : [112, 336];
        foreach ($widths as $width) {
            $height = (int) round($width * imagesy($original) / imagesx($original));
            $image = imagecreatetruecolor($width, $height);
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagecopyresampled($image, $original, 0, 0, 0, 0, $width, $height, imagesx($original), imagesy($original));
            if (!imagewebp($image, "$directory/$name-$width.webp", 78)) {
                throw new RuntimeException("Écriture impossible : $name ($width px)");
            }
        }
    }
}

ksort($previews);
$manifest = "<?php\n\n// Généré par bin/generate-guide-images.php.\nreturn ".var_export($previews, true).";\n";
if (file_put_contents(__DIR__.'/../config/guide-thumbnails.php', $manifest) === false) {
    throw new RuntimeException('Écriture impossible de l’index des vignettes.');
}
