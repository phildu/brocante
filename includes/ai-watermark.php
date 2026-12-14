<?php

// Filigrane « IA » dans le coin des images générées. L'original est gardé à côté (« photo.jpg » → « photo-ia.jpg ») :
// les générations suivantes repartent de lui, sinon la mention serait recopiée dans les nouvelles images.

/** Écrit la copie filigranée et retourne son chemin relatif ; le chemin d'origine si rien n'est à faire ou impossible. */
function ai_watermark_file(string $path, string $root): string
{
    if ($path === '' || preg_match('/-ia\.(jpe?g|png|webp)$/i', $path) || !preg_match('/^(.*)\.(jpe?g|png|webp)$/i', $path, $m)) return $path;
    $img = @imagecreatefromstring((string) @file_get_contents("$root/$path"));
    if (!$img) return $path;
    imagepalettetotruecolor($img);
    imagealphablending($img, true);
    $font = dirname(__DIR__) . '/assets/fonts/Poppins-SemiBold.ttf';
    $short = min(imagesx($img), imagesy($img));
    $size = max(9, (int) round($short * 0.035));
    $b = imagettfbbox($size, 0, $font, 'IA');
    [$tw, $th] = [$b[2] - $b[0], $b[1] - $b[7]];
    $pad = (int) round($size * 0.5);
    $margin = (int) round($short * 0.025);
    $x = imagesx($img) - $margin - $tw - 2 * $pad;
    $y = $margin; // en haut : le bas de la fiche porte déjà un bandeau
    imagefilledrectangle($img, $x, $y, $x + $tw + 2 * $pad, $y + $th + 2 * $pad, imagecolorallocatealpha($img, 0, 0, 0, 55));
    imagettftext($img, $size, 0, $x + $pad - $b[0], $y + $pad - $b[7], imagecolorallocate($img, 255, 255, 255), $font, 'IA');
    $new = $m[1] . '-ia.' . $m[2];
    $ok = match (strtolower($m[2])) {
        'png' => imagesavealpha($img, true) && imagepng($img, "$root/$new"),
        'webp' => imagewebp($img, "$root/$new", 88),
        default => imagejpeg($img, "$root/$new", 90),
    };
    return $ok ? $new : $path;
}

/** Image sans filigrane quand elle existe encore (chemin absolu ou relatif), pour s'en servir de source. */
function ai_clean_path(string $path): string
{
    $clean = (string) preg_replace('/-ia\.(jpe?g|png|webp)$/i', '.$1', $path);
    if ($clean === $path || !is_file($clean)) $clean = $path;
    // Mention « RECTO » / « VERSO » (includes/recto-verso-calibre.php) : même principe, retour à l'image sans elle.
    if (preg_match('/^(.*)-rv\.jpg$/i', $clean, $m)) {
        foreach (['.jpg', '.jpeg', '.png', '.webp'] as $ext) if (is_file($m[1] . $ext)) return $m[1] . $ext;
    }
    return $clean;
}

/** Filigrane toutes les images générées d'une pièce qui ne le sont pas encore (ordinateur et smartphone). */
function ai_watermark_product(string $ref, ?string $root = null): void
{
    $root ??= dirname(__DIR__);
    $stmt = db()->prepare("SELECT id, path, path_mobile FROM product_photos WHERE product_ref = ? AND is_illustration = 1 AND type = 'photo'");
    $stmt->execute([$ref]);
    foreach ($stmt->fetchAll() as $row) {
        $path = ai_watermark_file((string) $row['path'], $root);
        $mobile = $row['path_mobile'] === null ? null : ai_watermark_file((string) $row['path_mobile'], $root);
        if ($path !== $row['path'] || $mobile !== $row['path_mobile']) {
            db()->prepare('UPDATE product_photos SET path = ?, path_mobile = ? WHERE id = ?')->execute([$path, $mobile, $row['id']]);
        }
    }
}
