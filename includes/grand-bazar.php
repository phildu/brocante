<?php
/**
 * Le Grand Bazar : la méga-boutique du portail. Une vitrine publique (/grand-bazar/) qui réunit les articles en ligne des boutiques
 * de ce serveur ; chaque article renvoie à sa fiche dans sa boutique (le panier et le paiement restent ceux de la boutique).
 *
 * L'exploitant choisit dans le portail (portail/grand-bazar.php) ce qui y figure. Réglages : data/saas/grand-bazar.json. Tout est
 * inclus par défaut (une nouvelle boutique apparaît seule) : on enregistre seulement ce qui est retiré. La page reste fermée tant que
 * l'exploitant ne l'a pas publiée.
 */
require_once __DIR__ . '/saas.php';

const GRAND_BAZAR_NAME = 'Le Grand Bazar';
/** Nom de cache : le « _ » initial est refusé aux galeries (GALLERY_SLUG_PATTERN), aucune ne peut donc le porter. */
const GRAND_BAZAR_CACHE = '_grand-bazar';
const GRAND_BAZAR_PER_PAGE = 36;

function grand_bazar_file(): string
{
    return saas_data_dir() . '/saas/grand-bazar.json';
}

function grand_bazar_normalize(array $s): array
{
    $list = static fn ($v): array => array_values(array_unique(array_filter(array_map('strval', is_array($v) ? $v : []), 'strlen')));
    return [
        'published' => !empty($s['published']),
        'preview' => preg_match('/^[a-f0-9]{24}$/', (string) ($s['preview'] ?? '')) ? (string) $s['preview'] : '',
        'excluded_shops' => $list($s['excluded_shops'] ?? []),
        'excluded_cats' => $list($s['excluded_cats'] ?? []),
        'excluded_products' => $list($s['excluded_products'] ?? []),   // « boutique:référence »
    ];
}

function grand_bazar_settings(): array
{
    $file = grand_bazar_file();
    return grand_bazar_normalize(is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : []);
}

function grand_bazar_save(array $settings): bool
{
    $file = grand_bazar_file();
    $dir = dirname($file);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return false;
    $json = json_encode(grand_bazar_normalize($settings), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return @file_put_contents($file, $json, LOCK_EX) !== false;
}

/** Catalogue complet avant sélection : toutes les boutiques du serveur visibles dans l'annuaire (les boutiques fermées sont écartées). */
function grand_bazar_catalogue(string $requestOrigin, bool $refresh = false): array
{
    require_once __DIR__ . '/galleries.php';
    $hidden = saas_config()['hidden'];
    $members = [];
    foreach (array_keys(tenant_list()) as $slug) {
        if (!in_array($slug, $hidden, true)) $members[] = ['type' => 'local', 'slug' => (string) $slug, 'featured' => false];
    }
    return gallery_catalogue(['slug' => GRAND_BAZAR_CACHE, 'members' => $members], $requestOrigin, $refresh);
}

/** Applique la sélection de l'exploitant ; les boutiques sans article restant disparaissent. */
function grand_bazar_select(array $data, array $settings): array
{
    $noShop = array_flip($settings['excluded_shops']);
    $noCat = array_flip($settings['excluded_cats']);
    $noProduct = array_flip($settings['excluded_products']);
    $counts = [];
    $products = [];
    foreach ($data['products'] as $p) {
        if (isset($noShop[$p['shop']]) || isset($noCat[$p['cat_label']]) || isset($noProduct[$p['shop'] . ':' . $p['ref']])) continue;
        $products[] = $p;
        $counts[$p['shop']] = ($counts[$p['shop']] ?? 0) + 1;
    }
    $shops = [];
    foreach ($data['shops'] as $key => $shop) {
        if (isset($counts[$key])) $shops[$key] = ['count' => $counts[$key]] + $shop;
    }
    return ['shops' => $shops, 'products' => $products];
}

/** Recherche, filtres et tri de la page publique. */
function grand_bazar_filter(array $data, string $q, string $shop, string $cat, string $sort): array
{
    $products = array_values(array_filter($data['products'], static function (array $p) use ($data, $q, $shop, $cat): bool {
        if ($shop !== '' && $p['shop'] !== $shop) return false;
        if ($cat !== '' && $p['cat_label'] !== $cat) return false;
        return $q === '' || mb_stripos($p['name'] . ' ' . $p['description'] . ' ' . $p['cat_label'] . ' ' . ($data['shops'][$p['shop']]['name'] ?? ''), $q) !== false;
    }));
    usort($products, static fn (array $a, array $b): int => match ($sort) {
        'prix-asc' => [$a['price_cents'] ?? PHP_INT_MAX, $a['name']] <=> [$b['price_cents'] ?? PHP_INT_MAX, $b['name']],
        'prix-desc' => [$b['price_cents'] ?? -1, $a['name']] <=> [$a['price_cents'] ?? -1, $b['name']],
        'nom' => strcasecmp($a['name'], $b['name']),
        default => [$b['created_at'], $a['name']] <=> [$a['created_at'], $b['name']],
    });
    return $products;
}

/**
 * Retraits d'articles après enregistrement du choix d'une boutique : $listed = références affichées à l'écran, $removed = celles cochées.
 * Les retraits d'articles absents de l'écran (épuisés ou masqués pour l'instant) sont conservés.
 */
function grand_bazar_shop_choice(array $excluded, string $slug, array $listed, array $removed): array
{
    $keys = static fn (array $refs): array => array_map(static fn ($r): string => $slug . ':' . $r, $refs);
    return array_values(array_unique(array_merge(array_diff($excluded, $keys($listed)), $keys(array_intersect($listed, $removed)))));
}
