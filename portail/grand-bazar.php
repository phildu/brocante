<?php
// Le Grand Bazar (méga-boutique publique, /grand-bazar/) : publication et choix des boutiques, des univers et des articles qui y figurent.
require __DIR__ . '/_bootstrap.php';
require_once PORTAIL_ROOT . '/includes/grand-bazar.php';

$settings = grand_bazar_settings();
if ($settings['preview'] === '') {
    $settings['preview'] = bin2hex(random_bytes(12));
    grand_bazar_save($settings);
}
$all = grand_bazar_catalogue(saas_origin(), $_SERVER['REQUEST_METHOD'] !== 'POST');
$cats = [];
foreach ($all['products'] as $p) $cats[$p['cat_label']] = ($cats[$p['cat_label']] ?? 0) + 1;
ksort($cats, SORT_NATURAL | SORT_FLAG_CASE);
$shops = $all['shops'];
uasort($shops, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

$open = is_string($_GET['boutique'] ?? null) && isset($shops[$_GET['boutique']]) ? $_GET['boutique'] : '';
$openProducts = array_values(array_filter($all['products'], static fn (array $p): bool => $p['shop'] === $open));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    $back = '/portail/grand-bazar.php';
    if ($action === 'publish' || $action === 'unpublish') {
        $settings['published'] = $action === 'publish';
        $message = $settings['published'] ? 'Le Grand Bazar est publié : il est visible de tous.' : 'Le Grand Bazar est fermé au public.';
    } elseif ($action === 'selection') {
        $shown = array_map('strval', (array) ($_POST['shops'] ?? []));
        $shownCats = array_map('strval', (array) ($_POST['cats'] ?? []));
        // Ce qui n'est pas à l'écran (boutique fermée, univers vide) garde son réglage.
        $listed = array_map('strval', array_keys($shops));
        $listedCats = array_map('strval', array_keys($cats));
        $settings['excluded_shops'] = array_merge(array_diff($settings['excluded_shops'], $listed), array_diff($listed, $shown));
        $settings['excluded_cats'] = array_merge(array_diff($settings['excluded_cats'], $listedCats), array_diff($listedCats, $shownCats));
        $message = 'Sélection enregistrée.';
    } elseif ($action === 'products' && $open !== '') {
        $settings['excluded_products'] = grand_bazar_shop_choice($settings['excluded_products'], $open, array_column($openProducts, 'ref'), array_map('strval', (array) ($_POST['remove'] ?? [])));
        $message = 'Articles enregistrés.';
        $back .= '?boutique=' . rawurlencode($open) . '#articles';
    } else {
        $message = '';
    }
    if ($message !== '') {
        $ok = grand_bazar_save($settings);
        portail_flash($ok ? $message : "Impossible d'écrire data/saas/grand-bazar.json (droits du dossier data).", $ok ? 'ok' : 'error');
    }
    header('Location: ' . $back);
    exit;
}

$selected = grand_bazar_select($all, $settings);
$noProduct = array_flip($settings['excluded_products']);
$publicUrl = '/grand-bazar/' . ($settings['published'] ? '' : '?apercu=' . $settings['preview']);
$flash = portail_flash();
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Le Grand Bazar — Portail des commerces</title>
<link href="/assets/fonts.css" rel="stylesheet">
<link rel="stylesheet" href="/portail/portail.css">
<link rel="stylesheet" href="/portail/admin.css?v=2">
<style>
  .owrap { display: grid; gap: 16px; max-width: 1100px; margin: 0 auto; padding: 0 16px 56px; }
  .ocard { border: 1px solid var(--line); background: var(--panel); border-radius: 10px; padding: 16px; display: grid; gap: 12px; min-width: 0; }
  .ocard h2 { margin: 0; font-size: 1.02rem; }
  .muted { color: var(--muted); font-size: .88rem; margin: 0; }
  .checks { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 8px; }
  .check { display: flex; gap: 8px; align-items: center; border: 1px solid var(--line); border-radius: 8px; padding: 8px 10px; }
  .check span { flex: 1; min-width: 0; }
  .items { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 10px; }
  .item { display: grid; gap: 4px; align-content: start; border: 1px solid var(--line); border-radius: 8px; padding: 8px; font-size: .84rem; }
  .item img, .item .noimg { width: 100%; aspect-ratio: 1; object-fit: cover; border-radius: 6px; background: var(--line); }
  .item:has(input:checked) img { opacity: .35; }
</style>
</head>
<body>
<div class="app">
<?php portail_page_start([
    'title' => 'Le Grand Bazar',
    'eyebrow' => 'Boutiques',
    'desc' => 'La méga-boutique qui réunit les articles des boutiques. Chaque article renvoie à sa fiche : panier et paiement restent ceux de la boutique.',
    'actions' => '<a class="btn" href="' . e($publicUrl) . '" target="_blank" rel="noopener">' . ($settings['published'] ? 'Voir la page' : 'Voir l\'aperçu') . '</a>',
]); ?>

  <div class="owrap">
    <?php if ($flash): ?><p class="flash" data-kind="<?= e($flash['kind']) ?>" role="status"><?= e($flash['message']) ?></p><?php endif; ?>

    <section class="ocard">
      <h2><?= $settings['published'] ? 'Publié' : 'Non publié' ?></h2>
      <p class="muted"><?= count($selected['products']) ?> article(s) de <?= count($selected['shops']) ?> boutique(s) retenus sur <?= count($all['products']) ?> en ligne.</p>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <button class="btn<?= $settings['published'] ? '' : ' btn-primary' ?>" type="submit" name="action" value="<?= $settings['published'] ? 'unpublish' : 'publish' ?>"><?= $settings['published'] ? 'Fermer au public' : 'Publier le Grand Bazar' ?></button>
      </form>
    </section>

    <form class="ocard" method="post">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="selection">
      <h2>Boutiques affichées</h2>
      <p class="muted">Une nouvelle boutique est ajoutée d'office. Les boutiques en test, en pause ou masquées de l'annuaire n'apparaissent pas.</p>
      <div class="checks">
        <?php foreach ($shops as $key => $s): ?>
          <div class="check">
            <input type="checkbox" id="shop-<?= e($key) ?>" name="shops[]" value="<?= e($key) ?>"<?= in_array((string) $key, $settings['excluded_shops'], true) ? '' : ' checked' ?>>
            <span><label for="shop-<?= e($key) ?>"><?= e($s['name']) ?></label> <small class="muted">(<?= (int) $s['count'] ?>)</small><br><small class="muted"><?= e((string) $key) ?></small></span>
            <?php if ($s['count'] > 0): ?><a href="?boutique=<?= e(rawurlencode((string) $key)) ?>#articles">Articles</a><?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
      <h2>Univers affichés</h2>
      <div class="checks">
        <?php foreach ($cats as $label => $n): ?>
          <label class="check"><input type="checkbox" name="cats[]" value="<?= e((string) $label) ?>"<?= in_array((string) $label, $settings['excluded_cats'], true) ? '' : ' checked' ?>><span><?= e((string) $label) ?> <small class="muted">(<?= (int) $n ?>)</small></span></label>
        <?php endforeach; ?>
        <?php if (!$cats): ?><p class="muted">Aucun article en ligne dans les boutiques.</p><?php endif; ?>
      </div>
      <div><button class="btn btn-primary" type="submit">Enregistrer la sélection</button></div>
    </form>

    <?php if ($open !== ''): ?>
      <form class="ocard" method="post" id="articles" action="?boutique=<?= e(rawurlencode($open)) ?>">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="products">
        <h2>Articles de <?= e($shops[$open]['name']) ?></h2>
        <p class="muted">Cochez les articles à retirer du Grand Bazar. Ils restent en vente dans leur boutique.</p>
        <div class="items">
          <?php foreach ($openProducts as $p): ?>
            <label class="item">
              <?php if ($p['photo'] !== ''): ?><img src="<?= e($p['photo']) ?>" alt="" loading="lazy"><?php else: ?><span class="noimg"></span><?php endif; ?>
              <span><?= e($p['name']) ?></span>
              <span><input type="checkbox" name="remove[]" value="<?= e($p['ref']) ?>"<?= isset($noProduct[$open . ':' . $p['ref']]) ? ' checked' : '' ?>> Retirer</span>
            </label>
          <?php endforeach; ?>
        </div>
        <div><button class="btn btn-primary" type="submit">Enregistrer les articles</button></div>
      </form>
    <?php endif; ?>
  </div>
</div>
</body>
</html>
