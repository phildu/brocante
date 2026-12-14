<?php

// Images à refaire : quand une information qui sert aux images (taille, catégorie) change après leur génération, le
// vendeur voit un bouton « Régénérer les images ». Réglage « image_inputs » (ne voyage pas à l'échange) : les
// informations avec lesquelles les images actuelles ont été faites.

require_once __DIR__ . '/ai-watermark.php';
require_once __DIR__ . '/scale-photo.php';
require_once __DIR__ . '/unisex.php';

function image_inputs_of(array $product): string
{
    return implode('|', [trim((string) ($product['size_text'] ?? '')), (string) ($product['nature'] ?? ''), (string) ($product['sous_categorie'] ?? ''), product_is_unisex($product) ? 'unisexe' : '']);
}

function image_inputs_all(): array
{
    $stmt = db()->prepare("SELECT value FROM settings WHERE name = 'image_inputs'");
    $stmt->execute();
    $data = json_decode((string) $stmt->fetchColumn(), true);
    return is_array($data) ? $data : [];
}

/** $replace = faux : on garde ce qui est déjà noté (appel juste avant une modification de fiche). */
function image_inputs_remember(array $product, bool $replace = false): void
{
    $all = image_inputs_all();
    if (!$replace && isset($all[$product['ref']])) return;
    $all[$product['ref']] = image_inputs_of($product);
    db()->prepare("INSERT OR REPLACE INTO settings (name, value) VALUES ('image_inputs', ?)")
        ->execute([json_encode((object) $all, JSON_UNESCAPED_UNICODE)]);
}

function images_are_stale(array $product, ?array $all = null): bool
{
    $known = ($all ?? image_inputs_all())[$product['ref']] ?? null;
    if ($known === null || $known === image_inputs_of($product)) return false;
    foreach (product_photos_list($product['ref']) as $photo) {
        if ($photo['is_illustration']) return true;
    }
    return false;
}

/**
 * Refait les mises en situation (depuis les détourages) et la photo cotée avec les informations actuelles.
 * Les anciens fichiers restent sur le disque. Retourne un message d'erreur, ou null.
 */
function product_images_refresh(string $ref): ?string
{
    $product = get_product($ref);
    if (!$product) return 'Fiche introuvable.';
    if ($gate = ai_gate()) return $gate;
    ai_usage_context($ref);
    $cuts = $ambiances = [];
    foreach (product_photos_list($ref) as $photo) {
        if ($photo['is_hidden']) continue;
        if (str_starts_with($photo['label'], 'Détourée')) $cuts[] = $photo['path'];
        if (str_starts_with($photo['label'], 'Ambiance')) $ambiances[] = $photo;
    }
    foreach ($ambiances as $i => $photo) {
        if (!$cuts) return 'Aucune photo détourée pour repartir.';
        $source = dirname(__DIR__) . '/' . $cuts[min($i, count($cuts) - 1)];
        $gender = array_search($photo['label'], UNISEX_GENDERS, true);
        $scene = ambiance_scene($gender ? ['genre' => $gender] + $product : $product);
        $path = generate_desktop_image($source, build_ambiance_prompt('', $scene), 'product-' . $ref . '-ambiance', 1, true);
        if (!$path) return "La mise en situation n'a pas pu être régénérée (service d'images indisponible).";
        db()->prepare('UPDATE product_photos SET path = ?, path_mobile = NULL WHERE id = ?')->execute([$path, $photo['id']]);
        queue_mobile_variant((int) $photo['id'], $path);
    }
    unisex_ambiances($ref);
    product_scale_photo($ref);
    sync_cover_photo($ref);
    image_inputs_remember($product, true);
    return null;
}

/** Bandeau « informations modifiées » avec son bouton, pour les pièces concernées. */
function images_stale_html(array $products, string $back): string
{
    $all = image_inputs_all();
    $html = '';
    foreach ($products as $product) {
        if (!images_are_stale($product, $all)) continue;
        $html .= '<form method="post" action="/admin/regen-images.php" style="margin:4px 0;">' . shop_csrf_input()
            . '<input type="hidden" name="ref" value="' . h($product['ref']) . '"><input type="hidden" name="back" value="' . h($back) . '">'
            . '<strong>Réf. ' . h($product['ref']) . '</strong> — ' . h($product['name']) . ' : la taille, la catégorie ou l\'unisexe a changé. '
            . '<button type="submit" class="btn-small" onclick="this.textContent=\'Régénération en cours…\'">Régénérer les images</button></form>';
    }
    return $html === '' ? '' : '<div class="publish-status" data-kind="error" style="margin-bottom:20px;">' . $html . '</div>';
}

/** Bouton proposé tant que des images portent l'ancienne pastille « IA ». */
function watermark_outdated_html(array $products): string
{
    $count = 0;
    foreach ($products as $product) $count += count(ai_watermark_outdated($product['ref']));
    if (!$count) return '';
    return '<form method="post" action="/admin/regen-images.php" class="publish-status" data-kind="info" style="margin-bottom:20px;">' . shop_csrf_input()
        . '<input type="hidden" name="watermark" value="1">' . $count . ' image(s) portent encore l\'ancienne pastille « IA ». '
        . '<button type="submit" class="btn-small">Passer au filigrane fondu</button></form>';
}
