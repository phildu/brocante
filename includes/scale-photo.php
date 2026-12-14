<?php

// Photo cotée : une copie de la photo détourée avec ses dimensions approximatives (celles de la fiche, « taille »).
// Dessin local (GD), sans IA ; la photo détourée d'origine reste intacte (elle sert de source aux mises en situation).

require_once __DIR__ . '/ai-watermark.php';

const SCALE_PHOTO_LABEL = 'Échelle approximative';

/** Cotes en cm lues dans la taille : ['v' => hauteur sur la photo, 'h' => largeur sur la photo], selon le type de pièce. */
function scale_photo_dimensions(string $sizeText, string $nature): array
{
    $read = static function (string $re) use ($sizeText): ?int {
        return preg_match('/(?:' . $re . ')\s*:?\s*(?:env(?:iron|\.)?\s*)?(\d{1,3})\s*cm/iu', $sizeText, $m) && $m[1] > 0 ? (int) $m[1] : null;
    };
    $long = $read('long(?:ueur|\.)?');
    $large = $read('larg(?:eur|\.)?|diam(?:ètre|\.)?');
    $high = $read('haut(?:eur|\.)?');
    // « long. » d'un vêtement se lit de haut en bas ; celle d'un objet, de gauche à droite.
    $worn = in_array($nature, ['vetements', 'linge'], true);
    return array_filter(['v' => $high ?? ($worn ? $long : null), 'h' => $large ?? ($worn ? null : $long)]);
}

/** Dessine les cotes autour de l'objet (cherché sur fond blanc). Retourne le JPEG, ou null si rien à dessiner. */
function scale_photo_render(GdImage $src, array $dims, string $font): ?string
{
    $w = imagesx($src);
    $h = imagesy($src);
    $flat = imagecreatetruecolor($w, $h);
    imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
    imagecopy($flat, $src, 0, 0, 0, 0, $w, $h);
    $cols = $rows = [];
    $edge = (int) ceil(max($w, $h) * 0.03); // les taches de détourage collées aux bords ne sont pas l'objet
    for ($y = $edge; $y < $h - $edge; $y += 2) {
        for ($x = $edge; $x < $w - $edge; $x += 2) {
            $c = imagecolorat($flat, $x, $y);
            if (min(($c >> 16) & 255, ($c >> 8) & 255, $c & 255) < 225) {
                $cols[$x] = ($cols[$x] ?? 0) + 1;
                $rows[$y] = ($rows[$y] ?? 0) + 1;
            }
        }
    }
    // Trois points au moins par ligne ou colonne : les poussières du détourage sont ignorées.
    $xs = array_keys(array_filter($cols, static fn ($n) => $n >= 3));
    $ys = array_keys(array_filter($rows, static fn ($n) => $n >= 3));
    if (!$xs || !$ys || !$dims) return null;
    [$left, $right, $top, $bottom] = [min($xs), max($xs), min($ys), max($ys)];

    $pad = (int) round(max($w, $h) * 0.11);
    $out = imagecreatetruecolor($w + 2 * $pad, $h + 2 * $pad);
    // La marge reprend le blanc (souvent cassé) du détourage, sinon un cadre apparaît.
    $bg = imagecolorsforindex($flat, imagecolorat($flat, $edge, $edge));
    imagefill($out, 0, 0, imagecolorallocate($out, $bg['red'], $bg['green'], $bg['blue']));
    imagecopy($out, $flat, $pad + $edge, $pad + $edge, $edge, $edge, $w - 2 * $edge, $h - 2 * $edge);
    [$left, $right, $top, $bottom] = [$left + $pad, $right + $pad, $top + $pad, $bottom + $pad];
    $ink = imagecolorallocate($out, 60, 60, 60);
    $size = max(12, (int) round(max($w, $h) * 0.026));
    $gap = (int) round($pad * 0.35);
    $tick = (int) round($size * 0.6);
    imagesetthickness($out, max(2, (int) round($size / 8)));
    $text = static function (int $cx, int $cy, string $label, int $angle) use ($out, $font, $size, $ink): void {
        $b = imagettfbbox($size, $angle, $font, $label);
        $xs = [$b[0], $b[2], $b[4], $b[6]];
        $ys = [$b[1], $b[3], $b[5], $b[7]];
        imagettftext($out, $size, $angle, (int) ($cx - (min($xs) + max($xs)) / 2), (int) ($cy - (min($ys) + max($ys)) / 2), $ink, $font, $label);
    };
    if (isset($dims['v'])) {
        $x = $left - $gap;
        imageline($out, $x, $top, $x, $bottom, $ink);
        imageline($out, $x - $tick, $top, $x + $tick, $top, $ink);
        imageline($out, $x - $tick, $bottom, $x + $tick, $bottom, $ink);
        $text($x - (int) ($size * 1.3), (int) (($top + $bottom) / 2), 'env. ' . $dims['v'] . ' cm', 90);
    }
    if (isset($dims['h'])) {
        $y = $bottom + $gap;
        imageline($out, $left, $y, $right, $y, $ink);
        imageline($out, $left, $y - $tick, $left, $y + $tick, $ink);
        imageline($out, $right, $y - $tick, $right, $y + $tick, $ink);
        $text((int) (($left + $right) / 2), $y + (int) ($size * 1.5), 'env. ' . $dims['h'] . ' cm', 0);
    }
    ob_start();
    imagejpeg($out, null, 90);
    return (string) ob_get_clean();
}

/** Crée ou refait la photo cotée d'une pièce. $root : remplaçable (outils). Faux sans détourage ou sans dimension. */
function product_scale_photo(string $ref, ?string $root = null): bool
{
    $root ??= dirname(__DIR__);
    $product = get_product($ref);
    $cutout = $old = null;
    foreach (product_photos_list($ref) as $photo) {
        if ($photo['label'] === SCALE_PHOTO_LABEL) $old = $photo;
        elseif (str_starts_with($photo['label'], 'Détourée') && !$photo['is_hidden']) $cutout ??= $photo;
    }
    if (!$product || !$cutout) return false;
    $dims = scale_photo_dimensions((string) $product['size_text'], (string) ($product['nature'] ?? ''));
    $src = $dims ? @imagecreatefromstring((string) @file_get_contents(ai_clean_path($root . '/' . $cutout['path']))) : false;
    $bytes = $src ? scale_photo_render($src, $dims, dirname(__DIR__) . '/assets/fonts/Poppins-SemiBold.ttf') : null;
    if ($bytes === null) return false;
    $path = save_binary_photo($bytes, 'product-' . $ref . '-cotes', 'jpg', 1800);
    if (!$path) return false;
    if ($old) db()->prepare('UPDATE product_photos SET path = ? WHERE id = ?')->execute([$path, $old['id']]);
    else add_product_photo($ref, $path, SCALE_PHOTO_LABEL, true);
    return true;
}
