<?php

// Rapport des fiches : pour chaque information, son degré de certitude, ce qui manque, et ce que Vinted et Leboncoin
// exigent. L'IA remplit beaucoup de champs : tant que le vendeur ne les a pas vérifiés, ils restent « probables » ou
// « estimés ». Vérifications gardées dans le réglage « field_checks » (ne voyage pas à l'échange) : la valeur vérifiée
// est mémorisée, une modification ultérieure redemande donc la vérification.

require_once __DIR__ . '/resale-pack.php';

const LISTING_LEVELS = [
    'verifie' => ['Vérifié', '#1f7a3a'],
    'probable' => ['Probable', '#8a6d00'],
    'estime' => ['Estimé', '#b35300'],
    'manquant' => ['Manquant', '#b00020'],
];

/**
 * Champs suivis : libellé, colonne, niveau tant que non vérifié (« probable » : se voit sur la photo ; « estime » : à
 * mesurer, peser ou décider), plateformes qui l'exigent, réservé aux vêtements.
 */
function listing_fields(): array
{
    return [
        'name' => ['Titre', 'name', 'probable', ['vinted', 'leboncoin'], false],
        'description' => ['Description', 'description', 'probable', ['vinted', 'leboncoin'], false],
        'price' => ['Prix', 'price', 'estime', ['vinted', 'leboncoin'], false],
        'nature' => ['Catégorie', 'nature', 'probable', ['vinted', 'leboncoin'], false],
        'etat' => ['État', 'etat', 'estime', ['vinted', 'leboncoin'], false],
        'size_text' => ['Taille / dimensions', 'size_text', 'estime', ['vinted', 'leboncoin'], false],
        'weight_grams' => ['Poids (g)', 'weight_grams', 'estime', ['vinted', 'leboncoin'], false],
        'brand' => ['Marque', 'brand', 'probable', ['vinted'], false],
        'colors' => ['Couleurs', 'colors', 'probable', ['vinted'], true],
        'materials' => ['Matières', 'materials', 'probable', [], false],
    ];
}

function listing_checks_all(): array
{
    $stmt = db()->prepare("SELECT value FROM settings WHERE name = 'field_checks'");
    $stmt->execute();
    $data = json_decode((string) $stmt->fetchColumn(), true);
    return is_array($data) ? $data : [];
}

/** $fields : clés vérifiées par le vendeur, avec la valeur qu'elles ont aujourd'hui sur la fiche. */
function listing_checks_set(array $product, array $fields): void
{
    $all = listing_checks_all();
    $checked = [];
    foreach (listing_fields() as $key => [, $column]) {
        if (in_array($key, $fields, true)) $checked[$key] = (string) ($product[$column] ?? '');
    }
    if ($checked) $all[$product['ref']] = $checked;
    else unset($all[$product['ref']]);
    db()->prepare("INSERT OR REPLACE INTO settings (name, value) VALUES ('field_checks', ?)")
        ->execute([json_encode((object) $all, JSON_UNESCAPED_UNICODE)]);
}

/** Valeur absente, ou bouche-trou posé à la création de la fiche. */
function listing_is_missing(string $key, string $value): bool
{
    $value = trim($value);
    if ($value === '') return true;
    return match ($key) {
        'name' => $value === 'Pièce à décrire',
        'description' => $value === 'Description à compléter.',
        'price' => (float) price_input_value($value) <= 0,
        'weight_grams' => (int) $value <= 0,
        default => false,
    };
}

function listing_is_clothing(array $product): bool
{
    return ($product['nature'] ?? '') === 'vetements';
}

/** @return array<string, array{label:string, value:string, level:string, platforms:array}> */
function listing_product_report(array $product, array $checks = []): array
{
    $rows = [];
    foreach (listing_fields() as $key => [$label, $column, $unchecked, $platforms, $clothesOnly]) {
        if ($clothesOnly && !listing_is_clothing($product)) continue;
        $value = (string) ($product[$column] ?? '');
        if (listing_is_missing($key, $value)) $level = 'manquant';
        elseif (($checks[$key] ?? null) === $value) $level = 'verifie';
        // « (probable) », « env. », « ~ » : l'IA a elle-même signalé un doute.
        elseif (preg_match('/probable|env\.|environ|estim|approx|\?|~/iu', $value)) $level = 'estime';
        else $level = $unchecked;
        $rows[$key] = ['label' => $label, 'value' => $value, 'level' => $level, 'platforms' => $platforms];
    }
    return $rows;
}

/** Ce qui empêche de publier sur la plateforme : informations manquantes (et photo réelle). */
function listing_missing_for(array $rows, string $platform, int $realPhotos): array
{
    $missing = [];
    foreach ($rows as $row) {
        if ($row['level'] === 'manquant' && in_array($platform, $row['platforms'], true)) $missing[] = $row['label'];
    }
    if ($realPhotos < 1) $missing[] = 'Photo réelle';
    return $missing;
}
