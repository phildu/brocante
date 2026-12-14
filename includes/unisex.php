<?php

// Vêtement unisexe : deux mises en situation, une portée par une femme et une par un homme. Une pièce est unisexe si le
// vendeur l'a cochée (Rapport des fiches) ou si son titre / sa description le dit. Réglage « unisex_refs ».

require_once __DIR__ . '/ambiance-scenes.php';

const UNISEX_GENDERS = ['woman' => 'Ambiance — femme', 'man' => 'Ambiance — homme'];

function unisex_refs(): array
{
    $stmt = db()->prepare("SELECT value FROM settings WHERE name = 'unisex_refs'");
    $stmt->execute();
    return array_map('strval', (array) json_decode((string) $stmt->fetchColumn(), true));
}

function unisex_set(string $ref, bool $on): void
{
    $refs = array_values(array_diff(unisex_refs(), [$ref]));
    if ($on) $refs[] = $ref;
    db()->prepare("INSERT OR REPLACE INTO settings (name, value) VALUES ('unisex_refs', ?)")->execute([json_encode($refs)]);
}

function product_is_unisex(array $product): bool
{
    if (preg_match('/\b(unisexe?|mixte homme[ -]femme)\b/iu', ($product['name'] ?? '') . ' ' . ($product['description'] ?? ''))) return true;
    return isset($product['ref']) && in_array((string) $product['ref'], unisex_refs(), true);
}

/**
 * Crée les mises en situation femme et homme qui manquent à un vêtement unisexe ; la mise en situation unique est alors
 * masquée. $generate(source, consigne) → chemin de l'image, remplaçable (outils). Retourne le nombre d'images créées.
 */
function unisex_ambiances(string $ref, ?callable $generate = null, ?string $root = null): int
{
    $root ??= dirname(__DIR__);
    $product = get_product($ref);
    if (!$product || ($product['nature'] ?? '') !== 'vetements' || !product_is_unisex($product)) return 0;
    $generate ??= static fn (string $src, string $prompt): ?string => generate_desktop_image($src, $prompt, 'product-' . $ref . '-ambiance', 1, true);
    $source = null;
    $labels = [];
    foreach (product_photos_list($ref) as $photo) {
        $labels[] = $photo['label'];
        if (!$photo['is_hidden'] && str_starts_with($photo['label'], 'Détourée')) $source ??= $photo['path'];
    }
    if (!$source) return 0;
    $made = 0;
    foreach (UNISEX_GENDERS as $gender => $label) {
        if (in_array($label, $labels, true)) continue;
        $scene = ambiance_scene(['genre' => $gender] + $product);
        $path = $generate("$root/$source", build_ambiance_prompt('', $scene));
        if (!$path) continue;
        queue_mobile_variant(add_product_photo($ref, $path, $label, true), $path);
        $made++;
    }
    if ($made) db()->prepare("UPDATE product_photos SET is_hidden = 1 WHERE product_ref = ? AND label = 'Ambiance'")->execute([$ref]);
    sync_cover_photo($ref);
    return $made;
}
