<?php

// Recto et verso d'une même pièce, à la même échelle : les deux détourages sont recadrés sur un carré commun, l'objet à la
// même hauteur, avec la mention « RECTO » ou « VERSO » en haut à gauche. Dessin local (GD), sans IA ; l'original est gardé
// à côté (« photo.jpg » → « photo-rv.jpg ») et sert de source aux générations suivantes.

const RECTO_VERSO_BACK = '/(—|-)\s*(dos|verso|arrière|arriere)\b/iu';

/** Cadre [x, y, largeur, hauteur] de l'objet sur fond blanc (taches collées aux bords ignorées), ou null. */
function cutout_object_box(GdImage $img): ?array
{
    $w = imagesx($img);
    $h = imagesy($img);
    $edge = (int) ceil(max($w, $h) * 0.03);
    $cols = $rows = [];
    for ($y = $edge; $y < $h - $edge; $y += 2) {
        for ($x = $edge; $x < $w - $edge; $x += 2) {
            $c = imagecolorat($img, $x, $y);
            if (min(($c >> 16) & 255, ($c >> 8) & 255, $c & 255) < 225) {
                $cols[$x] = ($cols[$x] ?? 0) + 1;
                $rows[$y] = ($rows[$y] ?? 0) + 1;
            }
        }
    }
    $xs = array_keys(array_filter($cols, static fn ($n) => $n >= 3));
    $ys = array_keys(array_filter($rows, static fn ($n) => $n >= 3));
    return $xs && $ys ? [min($xs), min($ys), max($xs) - min($xs) + 1, max($ys) - min($ys) + 1] : null;
}

/** @return ?array{0: GdImage, 1: GdImage} le recto et le verso sur le même carré, l'objet à la même hauteur. */
function recto_verso_calibrate_images(GdImage $front, GdImage $back, string $font): ?array
{
    $boxes = [cutout_object_box($front), cutout_object_box($back)];
    if (!$boxes[0] || !$boxes[1]) return null;
    $height = $boxes[0][3];
    $widths = [$boxes[0][2], (int) round($boxes[1][2] * $height / $boxes[1][3])];
    $side = (int) ceil(max($height, ...$widths) * 1.25);
    $out = [];
    foreach ([[$front, 'RECTO'], [$back, 'VERSO']] as $i => [$src, $tag]) {
        [$x, $y, $w, $h] = $boxes[$i];
        $canvas = imagecreatetruecolor($side, $side);
        // Fond repris du détourage (blanc souvent cassé), sinon un cadre apparaît autour de l'objet.
        $bg = imagecolorsforindex($src, imagecolorat($src, (int) (imagesx($src) * 0.04), (int) (imagesy($src) * 0.04)));
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, $bg['red'], $bg['green'], $bg['blue']));
        imagecopyresampled($canvas, $src, intdiv($side - $widths[$i], 2), intdiv($side - $height, 2), $x, $y, $widths[$i], $height, $w, $h);
        $size = max(10, (int) round($side * 0.032));
        imagettftext($canvas, $size, 0, (int) ($side * 0.03), (int) ($side * 0.03) + $size, imagecolorallocate($canvas, 60, 60, 60), $font, $tag);
        $out[] = $canvas;
    }
    return $out;
}

/** Calibre la paire recto / verso d'une pièce, si elle existe et ne l'est pas déjà. $root : remplaçable (outils). */
function recto_verso_calibrate(string $ref, ?string $root = null): bool
{
    $root ??= dirname(__DIR__);
    require_once __DIR__ . '/ai-watermark.php';
    $front = $back = null;
    foreach (product_photos_list($ref) as $photo) {
        if (!str_starts_with($photo['label'], 'Détourée') || $photo['is_hidden'] && !preg_match(RECTO_VERSO_BACK, $photo['label'])) continue;
        if (preg_match(RECTO_VERSO_BACK, $photo['label'])) $back ??= $photo;
        else $front ??= $photo;
    }
    if (!$front || !$back || preg_match('/-rv(-iaf?)?\.jpg$/', $back['path'])) return false;
    $load = static fn (string $path) => @imagecreatefromstring((string) @file_get_contents(ai_clean_path("$root/$path")));
    $a = $load($front['path']);
    $b = $load($back['path']);
    $pair = $a && $b ? recto_verso_calibrate_images($a, $b, dirname(__DIR__) . '/assets/fonts/Poppins-SemiBold.ttf') : null;
    if (!$pair) return false;
    foreach ([[$front, $pair[0], 'recto'], [$back, $pair[1], 'verso']] as [$photo, $image, $side]) {
        $new = preg_replace('/(-iaf?)?\.(jpe?g|png|webp)$/i', '', $photo['path']) . '-rv.jpg';
        if (!imagejpeg($image, "$root/$new", 92)) return false;
        $label = trim((string) preg_replace('/\s*(—|-)\s*(recto|dos|verso|arrière|arriere)\b.*$/iu', '', $photo['label'])) . ' — ' . $side;
        db()->prepare('UPDATE product_photos SET path = ?, path_mobile = NULL, label = ?, is_hidden = 0 WHERE id = ?')->execute([$new, $label, $photo['id']]);
    }
    sync_cover_photo($ref);
    return true;
}
