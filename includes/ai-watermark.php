<?php

// Filigrane « IA » fondu dans le coin des images générées. L'original est gardé à côté (« photo.jpg » → « photo-iaf.jpg ») :
// les générations suivantes repartent de lui, sinon la mention serait recopiée dans les nouvelles images.
// « -ia » : ancienne mention (pastille sombre), remplaçable par le filigrane (ai_watermark_refresh).

/** Écrit la copie filigranée et retourne son chemin relatif ; le chemin d'origine si rien n'est à faire ou impossible. */
function ai_watermark_file(string $path, string $root): string
{
    if ($path === '' || preg_match('/-iaf?\.(jpe?g|png|webp)$/i', $path) || !preg_match('/^(.*)\.(jpe?g|png|webp)$/i', $path, $m)) return $path;
    $img = @imagecreatefromstring((string) @file_get_contents("$root/$path"));
    if (!$img) return $path;
    imagepalettetotruecolor($img);
    imagealphablending($img, true);
    $font = dirname(__DIR__) . '/assets/fonts/Poppins-SemiBold.ttf';
    $short = min(imagesx($img), imagesy($img));
    $size = max(8, (int) round($short * 0.028));
    $b = imagettfbbox($size, 0, $font, 'IA');
    $margin = (int) round($short * 0.025);
    $x = imagesx($img) - $margin - ($b[2] - $b[0]) - $b[0];
    $y = $margin - $b[7]; // en haut : le bas de la fiche porte déjà un bandeau
    // Sans pastille : blanc translucide, avec une ombre très légère pour rester lisible sur fond clair.
    $shift = max(1, (int) round($size / 14));
    imagettftext($img, $size, 0, $x + $shift, $y + $shift, imagecolorallocatealpha($img, 0, 0, 0, 96), $font, 'IA');
    imagettftext($img, $size, 0, $x, $y, imagecolorallocatealpha($img, 255, 255, 255, 55), $font, 'IA');
    $new = $m[1] . '-iaf.' . $m[2];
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
    $clean = (string) preg_replace('/-iaf?\.(jpe?g|png|webp)$/i', '.$1', $path);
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

/** Images d'une pièce portant encore l'ancienne pastille et dont l'original existe : [id => [path, path_mobile]]. */
function ai_watermark_outdated(string $ref, ?string $root = null): array
{
    $root ??= dirname(__DIR__);
    $stmt = db()->prepare("SELECT id, path, path_mobile FROM product_photos WHERE product_ref = ? AND is_illustration = 1 AND type = 'photo'");
    $stmt->execute([$ref]);
    $old = static fn (?string $p): bool => $p !== null && preg_match('/-ia\.(jpe?g|png|webp)$/i', $p) && ai_clean_path("$root/$p") !== "$root/$p";
    return array_column(array_filter($stmt->fetchAll(), static fn ($r) => $old($r['path']) || $old($r['path_mobile'])), null, 'id');
}

/** Remplace l'ancienne pastille par le filigrane fondu (nouveau fichier : l'ancien reste, aucun cache à vider). */
function ai_watermark_refresh(string $ref, ?string $root = null): int
{
    $root ??= dirname(__DIR__);
    $again = static function (?string $p) use ($root): ?string {
        if ($p === null || !preg_match('/-ia\.(jpe?g|png|webp)$/i', $p)) return $p;
        $clean = ai_clean_path("$root/$p");
        return $clean === "$root/$p" ? $p : ai_watermark_file(substr($clean, strlen($root) + 1), $root);
    };
    $rows = ai_watermark_outdated($ref, $root);
    foreach ($rows as $id => $row) {
        db()->prepare('UPDATE product_photos SET path = ?, path_mobile = ? WHERE id = ?')->execute([$again($row['path']), $again($row['path_mobile']), $id]);
    }
    return count($rows);
}
