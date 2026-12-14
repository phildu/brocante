<?php

// Alertes « à vérifier » : à l'ajout d'une pièce, l'IA la compare aux pièces voisines du catalogue (même pièce vue de
// face et de dos, saisie deux fois…) et signale ce qu'elle ne peut pas trancher. Les alertes restent affichées en haut
// du catalogue tant que le vendeur ne les a pas retirées. Réglage « catalog_alerts » (ne voyage pas à l'échange).

const CATALOG_ALERT_CANDIDATES = 8;

function catalog_alerts_all(): array
{
    $stmt = db()->prepare("SELECT value FROM settings WHERE name = 'catalog_alerts'");
    $stmt->execute();
    $data = json_decode((string) $stmt->fetchColumn(), true);
    return is_array($data) ? $data : [];
}

function catalog_alerts_set(string $ref, array $messages): void
{
    $all = catalog_alerts_all();
    if ($messages) $all[$ref] = array_values($messages);
    else unset($all[$ref]);
    db()->prepare("INSERT OR REPLACE INTO settings (name, value) VALUES ('catalog_alerts', ?)")
        ->execute([json_encode((object) $all, JSON_UNESCAPED_UNICODE)]);
}

/** Pièces voisines à comparer : même sous-catégorie, sinon même nature, sinon même univers ; les plus récentes. */
function catalog_alerts_candidates(array $product): array
{
    foreach (['sous_categorie', 'nature', 'cat'] as $field) {
        if (($product[$field] ?? '') === '') continue;
        $stmt = db()->prepare("SELECT * FROM products WHERE $field = ? AND ref != ? ORDER BY created_at DESC, rowid DESC LIMIT " . CATALOG_ALERT_CANDIDATES);
        $stmt->execute([$product[$field], $product['ref']]);
        return $stmt->fetchAll();
    }
    return [];
}

/** Réponse JSON de l'IA → messages en français. Seules les références réellement comparées sont retenues. */
function catalog_alerts_parse(string $text, array $refs): array
{
    $data = json_decode((string) preg_replace('/^```(?:json)?\s*|\s*```$/', '', trim($text)), true);
    if (!is_array($data)) return [];
    $messages = [];
    foreach ((array) ($data['same'] ?? []) as $same) {
        $ref = (string) ($same['ref'] ?? '');
        if (!in_array($ref, $refs, true)) continue;
        $why = mb_substr(trim((string) ($same['raison'] ?? '')), 0, 160);
        $messages[] = 'Peut-être la même pièce que la réf. ' . $ref . ($why !== '' ? ' : ' . rtrim($why, ' .') : '') . '. À fusionner ?';
    }
    foreach (array_slice((array) ($data['doutes'] ?? []), 0, 3) as $doubt) {
        $doubt = is_string($doubt) ? mb_substr(trim($doubt), 0, 160) : '';
        if ($doubt !== '') $messages[] = $doubt;
    }
    return $messages;
}

/** Compare la pièce à ses voisines et enregistre ses alertes. $describe et $root : remplaçables (tests, outils). */
function catalog_alerts_check(string $ref, ?callable $describe = null, ?string $root = null): array
{
    $root ??= dirname(__DIR__);
    $photo = static function (string $ref) use ($root): ?string {
        // Fiche ajoutée à la main : la photo est sur la fiche, pas encore dans la galerie.
        $source = product_source_photos($ref)[0]['path'] ?? (string) (get_product($ref)['photo'] ?? '');
        return $source !== '' && is_file("$root/$source") ? "$root/$source" : null;
    };
    $product = get_product($ref);
    $main = $product ? $photo($ref) : null;
    if ($main === null) return [];
    $images = [];
    $list = [];
    foreach (catalog_alerts_candidates($product) as $other) {
        if (($path = $photo($other['ref'])) === null) continue;
        $images[] = downscale_for_ai($path, 768, 80) ?? $path;
        $list[$other['ref']] = 'image ' . (count($images) + 1) . ' = réf. ' . $other['ref'] . ' « ' . $other['name'] . ' »';
    }
    $prompt = 'Image 1 : une pièce d\'occasion que le vendeur vient d\'ajouter (« ' . $product['name'] . ' »). '
        . ($list ? 'Pièces déjà au catalogue : ' . implode(' ; ', $list) . '. ' : '')
        . 'Réponds UNIQUEMENT en JSON strict : {"same": [{"ref": "réf.", "raison": "courte"}], "doutes": ["phrase courte en français"]}. '
        . '« same » : les pièces du catalogue qui pourraient être le MÊME objet que l\'image 1. Un vêtement peut être très différent de face et de dos '
        . '(dos uni, devant brodé) : compare la coupe, la longueur, la ceinture, les côtés et les galons. Au moindre doute sérieux, signale-le. '
        . '« doutes » : au plus 3 points que le vendeur doit vérifier parce que la photo ne permet pas de trancher (face ou dos, matière, marque, défaut, photo floue). Listes vides si tout est clair.';
    $describe ??= 'gemini_describe_image';
    $small = downscale_for_ai($main, 768, 80) ?? $main;
    $text = (string) $describe($small, $prompt, 1, $images);
    foreach (array_merge($images, [$small]) as $tmp) if (!str_starts_with($tmp, $root)) @unlink($tmp);
    if ($text === '') return [];
    $messages = catalog_alerts_parse($text, array_map('strval', array_keys($list)));
    catalog_alerts_set($ref, $messages);
    return $messages;
}

/** Bandeau du catalogue : les alertes des pièces encore présentes, chacune avec son bouton « C'est vérifié ». */
function catalog_alerts_html(): string
{
    $rows = '';
    foreach (catalog_alerts_all() as $ref => $messages) {
        $ref = (string) $ref;
        $product = get_product($ref);
        if (!$product) continue;
        $rows .= '<li><a href="#produit-' . h($ref) . '"><strong>Réf. ' . h($ref) . '</strong> — ' . h($product['name']) . '</a><br>'
            . implode('<br>', array_map('h', (array) $messages))
            . '<form method="post" action="/admin/catalog.php" style="margin:4px 0 10px;">' . shop_csrf_input()
            . '<button type="submit" class="btn-small" name="alert_done" value="' . h($ref) . '">C\'est vérifié</button></form></li>';
    }
    return $rows === '' ? '' : '<div class="publish-status" data-kind="error" style="margin-bottom:20px;"><strong>À vérifier</strong><ul>' . $rows . '</ul></div>';
}
