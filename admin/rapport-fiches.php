<?php
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/listing-report.php';
require_once __DIR__ . '/../includes/image-refresh.php';
require_admin();

// Saisie : on enregistre les valeurs corrigées, puis les cases « vérifié ».
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    shop_require_csrf();
    $product = get_product((string) ($_POST['ref'] ?? ''));
    if ($product) {
        image_inputs_remember($product);
        $values = (array) ($_POST['v'] ?? []);
        $set = [];
        foreach (array_keys(listing_product_report($product)) as $key) {
            if ($key === 'nature' || !isset($values[$key]) || !is_string($values[$key])) continue;
            $value = trim($values[$key]);
            if ($value === (string) $product[$key]) continue;
            $value = match ($key) {
                'price' => price_from_input($value, (string) $product['price']),
                'etat' => product_condition_key($value) ?: null,
                'colors' => product_colors_clean($value),
                'weight_grams' => max(0, (int) $value),
                default => mb_substr($value, 0, $key === 'description' ? 4000 : 200),
            };
            if (in_array($key, ['name', 'description'], true) && $value === '') continue;
            $set[$key] = $value;
            if ($key === 'weight_grams') $set['weight_text'] = $value > 0 ? product_weight_text($value) : '';
        }
        if ($set) {
            db()->prepare('UPDATE products SET ' . implode(' = ?, ', array_keys($set)) . ' = ? WHERE ref = ?')
                ->execute([...array_values($set), $product['ref']]);
            $product = get_product($product['ref']);
        }
        unisex_set($product['ref'], !empty($_POST['unisex']));
        listing_checks_set($product, array_map('strval', array_keys((array) ($_POST['ok'] ?? []))));
        flash_set('Fiche ' . $product['ref'] . ' enregistrée.');
    }
    header('Location: /admin/rapport-fiches.php#fiche-' . rawurlencode((string) ($_POST['ref'] ?? '')));
    exit;
}

$content = get_content();
$flash = flash_get();
$checks = listing_checks_all();
$products = db()->query('SELECT * FROM products WHERE is_hidden = 0 ORDER BY ref')->fetchAll();
$reports = [];
$totals = array_fill_keys(array_keys(LISTING_LEVELS), 0);
$ready = ['vinted' => 0, 'leboncoin' => 0];
foreach ($products as $p) {
    $rows = listing_product_report($p, $checks[$p['ref']] ?? []);
    $photos = count(product_source_photos($p['ref']));
    $missing = [];
    foreach (resale_pack_platforms() as $key => $platform) {
        $missing[$key] = listing_missing_for($rows, $key, $photos);
        if (!$missing[$key]) $ready[$key]++;
    }
    foreach ($rows as $row) $totals[$row['level']]++;
    $reports[] = [$p, $rows, $missing];
}
$badge = static fn (string $level): string => '<span style="display:inline-block;padding:1px 8px;border-radius:10px;background:#fff;border:1px solid ' . LISTING_LEVELS[$level][1] . ';color:' . LISTING_LEVELS[$level][1] . ';font-size:.8rem;white-space:nowrap;">' . LISTING_LEVELS[$level][0] . '</span>';
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Rapport des fiches — <?= h($content['site_name'] ?? 'Boutique') ?></title>
<?= tenant_head_html() ?>
<link rel="stylesheet" href="/assets/style.css">
<style>
  .rf { width: 100%; border-collapse: collapse; } .rf td { padding: 4px 6px; border-bottom: 1px solid var(--line); vertical-align: middle; }
  .rf input[type="text"], .rf input[type="number"], .rf textarea, .rf select { width: 100%; box-sizing: border-box; }
  .rf-card { border: 1px solid var(--line); padding: 14px; margin-bottom: 22px; }
  @media (max-width: 600px) { .rf tr { display: flex; flex-wrap: wrap; gap: 4px; padding: 6px 0; border-bottom: 1px solid var(--line); } .rf td { border: 0; } .rf td:nth-child(2) { flex: 1 1 100%; } }
  @media print { header, nav, footer, .rf-actions { display: none !important; } .rf-card { break-inside: avoid; } }
</style>
</head>
<body>
<?php include __DIR__ . '/../includes/icons.php'; ?>
<?php $adminNav = 'catalogue'; include __DIR__ . '/../includes/admin-nav.php'; ?>
<main><section class="tight"><div class="wrap">
  <p class="eyebrow"><a href="/admin/catalog.php">← Catalogue</a></p>
  <h1 style="font-size:2rem;margin:12px 0;">Rapport des fiches (<?= count($reports) ?> pièces en ligne)</h1>
  <?php if ($flash): ?><p class="publish-status" data-kind="<?= h($flash['kind']) ?>"><?= h($flash['message']) ?></p><?php endif; ?>
  <?= images_stale_html($products, '/admin/rapport-fiches.php') ?>
  <p><?php foreach ($totals as $level => $n): ?><?= $badge($level) ?> <strong><?= $n ?></strong> &nbsp; <?php endforeach; ?></p>
  <p>Prêtes pour Vinted : <strong><?= $ready['vinted'] ?></strong> / <?= count($reports) ?> — pour Leboncoin : <strong><?= $ready['leboncoin'] ?></strong> / <?= count($reports) ?></p>
  <p class="hint">« Probable » : lu sur la photo par l'IA. « Estimé » : à mesurer, peser ou confirmer. Corrigez, cochez « vérifié » et enregistrez.</p>

  <?php foreach ($reports as [$p, $rows, $missing]): ?>
    <form method="post" class="rf-card" id="fiche-<?= h($p['ref']) ?>">
      <?= shop_csrf_input() ?><input type="hidden" name="ref" value="<?= h($p['ref']) ?>">
      <h2 style="font-size:1.2rem;margin:0 0 6px;">Réf. <?= h($p['ref']) ?> — <?= h($p['name']) ?></h2>
      <?php foreach (resale_pack_platforms() as $key => $platform): ?>
        <p style="margin:2px 0;color:<?= $missing[$key] ? '#b00020' : '#1f7a3a' ?>;"><strong><?= h($platform['label']) ?> :</strong>
          <?= $missing[$key] ? 'il manque ' . h(mb_strtolower(implode(', ', $missing[$key]))) : 'rien ne manque' ?></p>
      <?php endforeach; ?>
      <table class="rf">
        <?php foreach ($rows as $key => $row): ?>
          <tr>
            <td><?= h($row['label']) ?><?= $row['platforms'] ? ' *' : '' ?></td>
            <td>
              <?php if ($key === 'etat'): ?><select name="v[etat]"><?= product_condition_select_html($p['etat'] ?: null) ?></select>
              <?php elseif ($key === 'description'): ?><textarea name="v[description]" rows="3"><?= h($row['value']) ?></textarea>
              <?php elseif ($key === 'nature'): ?><?= h(product_nature_text($p['nature'] ?? null, $p['sous_categorie'] ?? null) ?: 'À choisir dans la fiche') ?>
              <?php elseif ($key === 'weight_grams'): ?><input type="number" min="0" name="v[weight_grams]" value="<?= (int) $row['value'] ?: '' ?>">
              <?php elseif ($key === 'price'): ?><input type="text" name="v[price]" value="<?= h($row['value']) ?>">
              <?php else: ?><input type="text" name="v[<?= h($key) ?>]" value="<?= h($row['value']) ?>"<?= $key === 'brand' ? ' placeholder="ex : Sans marque"' : '' ?>>
              <?php endif; ?>
            </td>
            <td><?= $badge($row['level']) ?></td>
            <td><label style="white-space:nowrap;"><input type="checkbox" name="ok[<?= h($key) ?>]" value="1"<?= $row['level'] === 'verifie' ? ' checked' : '' ?>> vérifié</label></td>
          </tr>
        <?php endforeach; ?>
      </table>
      <?php if (($p['nature'] ?? '') === 'vetements'): ?>
        <p style="margin:8px 0 0;"><label><input type="checkbox" name="unisex" value="1"<?= product_is_unisex($p) ? ' checked' : '' ?>> Unisexe (mises en situation femme et homme)</label></p>
      <?php endif; ?>
      <p class="rf-actions" style="margin:10px 0 0;"><button type="submit" class="btn-small">Enregistrer</button></p>
    </form>
  <?php endforeach; ?>
  <p class="hint">* demandé par au moins une des deux plateformes. Les annonces utilisent vos vraies photos, jamais les images générées.</p>
</div></section></main>
</body>
</html>
