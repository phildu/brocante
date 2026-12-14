<?php

// Photo de détail : gros plan découpé dans la photo d'origine (vrais pixels). Si la zone est trop floue, l'IA la
// reconstitue ; l'image est alors marquée comme générée (filigrane « IA », mention dans « Détails de l'image »).

const DETAIL_PHOTO_LABEL = 'Détail';
const DETAIL_PHOTO_AI_LABEL = 'Détail (reconstitué par IA)';
/** En dessous de cette netteté (variance du laplacien, image ramenée à 256 px), le gros plan est jugé flou. */
const DETAIL_SHARPNESS_MIN = 60.0;

function detail_sharpness(GdImage $img): float
{
    $small = imagescale($img, 256, 256);
    $grey = [];
    for ($y = 0; $y < 256; $y++) {
        for ($x = 0; $x < 256; $x++) {
            $c = imagecolorat($small, $x, $y);
            $grey[$y][$x] = 0.299 * (($c >> 16) & 255) + 0.587 * (($c >> 8) & 255) + 0.114 * ($c & 255);
        }
    }
    $sum = $sq = 0.0;
    for ($y = 1; $y < 255; $y++) {
        for ($x = 1; $x < 255; $x++) {
            $v = $grey[$y - 1][$x] + $grey[$y + 1][$x] + $grey[$y][$x - 1] + $grey[$y][$x + 1] - 4 * $grey[$y][$x];
            $sum += $v;
            $sq += $v * $v;
        }
    }
    $n = 254 * 254;
    return $sq / $n - ($sum / $n) ** 2;
}

/** Réponse de l'IA {"x","y","l"} (centre et côté, en fractions) → carré en pixels, toujours dans l'image. */
function detail_square(string $answer, int $w, int $h): array
{
    $data = preg_match('/\{[^}]*\}/', $answer, $m) ? json_decode($m[0], true) : null;
    $num = static fn (string $k, float $default): float => is_numeric($data[$k] ?? null) ? (float) $data[$k] : $default;
    $side = (int) round(max(0.2, min(0.6, $num('l', 0.35))) * min($w, $h));
    $x = (int) round(max(0, min($w - $side, $num('x', 0.5) * $w - $side / 2)));
    $y = (int) round(max(0, min($h - $side, $num('y', 0.5) * $h - $side / 2)));
    return ['x' => $x, 'y' => $y, 'width' => $side, 'height' => $side];
}

/**
 * Crée la photo de détail d'une pièce si elle n'en a pas. $describe, $generate et $root : remplaçables (outils, tests).
 */
function product_detail_photo(string $ref, ?callable $describe = null, ?callable $generate = null, ?string $root = null): bool
{
    $root ??= dirname(__DIR__);
    $describe ??= 'gemini_describe_image';
    $generate ??= static fn (string $src, string $prompt): ?string => generate_image_for_ratio($src, $prompt, '1:1', 1, true, [], 1.0);
    foreach (product_photos_list($ref) as $photo) {
        if (str_starts_with($photo['label'], DETAIL_PHOTO_LABEL)) return false;
    }
    $source = product_source_photos($ref)[0]['path'] ?? '';
    $img = $source !== '' ? @imagecreatefromstring((string) @file_get_contents("$root/$source")) : false;
    if (!$img) return false;
    $small = downscale_for_ai("$root/$source", 768, 80) ?? "$root/$source";
    $answer = (string) $describe($small, 'Sur cette photo d\'un article d\'occasion, où est le détail le plus utile à montrer de près à un acheteur '
        . '(broderie, matière, fermeture, étiquette, marquage, usure) ? Il doit être SUR l\'article. Réponds uniquement en JSON : '
        . '{"x": centre horizontal de 0 à 1, "y": centre vertical de 0 à 1, "l": côté du carré de 0.2 à 0.5 rapporté au plus petit côté}.');
    if ($small !== "$root/$source") @unlink($small);
    $crop = imagecrop($img, detail_square($answer, imagesx($img), imagesy($img)));
    if (!$crop) return false;
    $blurry = detail_sharpness($crop) < DETAIL_SHARPNESS_MIN || imagesx($crop) < 300;
    ob_start();
    imagejpeg($crop, null, 92);
    $bytes = (string) ob_get_clean();
    $label = DETAIL_PHOTO_LABEL;
    if ($blurry) {
        $tmp = tempnam(sys_get_temp_dir(), 'det') . '.jpg';
        file_put_contents($tmp, $bytes);
        $sharp = $generate($tmp, 'This is a blurry close-up cropped from a real photo of a secondhand item. Re-render this EXACT close-up sharp and well lit: '
            . 'same framing, same colors, same pattern, same material and same wear marks. Reconstruct fine texture only where it is obvious; '
            . 'do not invent text, logos, labels, ornaments or defects, and do not remove any defect.');
        @unlink($tmp);
        if ($sharp) [$bytes, $label] = [$sharp, DETAIL_PHOTO_AI_LABEL];
    }
    $path = save_binary_photo($bytes, 'product-' . $ref . '-detail', 'jpg', 1800);
    if (!$path) return false;
    add_product_photo($ref, $path, $label, $label === DETAIL_PHOTO_AI_LABEL);
    return true;
}
