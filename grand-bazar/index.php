<?php
// Le Grand Bazar : les articles des boutiques réunis sur une page, chacun renvoyant à sa fiche. Données et choix : includes/grand-bazar.php.
require_once __DIR__ . '/../includes/grand-bazar.php';

$cfg = saas_config();
$settings = grand_bazar_settings();
$token = is_string($_GET['apercu'] ?? null) ? $_GET['apercu'] : '';
$preview = $settings['preview'] !== '' && hash_equals($settings['preview'], $token);
if (!$settings['published'] && !$preview) {
    http_response_code(404);
    header('X-Robots-Tag: noindex, nofollow');
    saas_page_start('Page introuvable — ' . $cfg['name'], 'Cette page n\'est pas disponible.');
    echo '<div class="wrap"><div class="page-title"><h1>Page introuvable</h1><p class="lede">Le Grand Bazar n\'est pas encore ouvert. <a href="/annuaire/">Voir les commerces →</a></p></div></div>';
    saas_page_end();
    exit;
}
if (!$settings['published']) header('X-Robots-Tag: noindex, nofollow');

$str = static fn (string $k): string => is_string($_GET[$k] ?? null) ? trim($_GET[$k]) : '';
$data = grand_bazar_select(grand_bazar_catalogue(saas_origin()), $settings);
$shops = $data['shops'];
uasort($shops, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
$cats = [];
foreach ($data['products'] as $p) $cats[$p['cat_label']] = ($cats[$p['cat_label']] ?? 0) + 1;
ksort($cats, SORT_NATURAL | SORT_FLAG_CASE);

$q = $str('q');
$shop = $str('commerce');
$cat = $str('cat');
$sorts = ['recent' => 'Nouveautés', 'prix-asc' => 'Prix croissant', 'prix-desc' => 'Prix décroissant', 'nom' => 'Nom'];
$sort = isset($sorts[$str('tri')]) ? $str('tri') : 'recent';
$products = grand_bazar_filter($data, $q, $shop, $cat, $sort);
$total = count($products);
$pages = max(1, (int) ceil($total / GRAND_BAZAR_PER_PAGE));
$page = min($pages, max(1, (int) $str('page')));
$visible = array_slice($products, ($page - 1) * GRAND_BAZAR_PER_PAGE, GRAND_BAZAR_PER_PAGE);
$url = static function (int $n) use ($q, $shop, $cat, $sort, $preview, $token): string {
    $query = array_filter(['q' => $q, 'commerce' => $shop, 'cat' => $cat, 'tri' => $sort === 'recent' ? '' : $sort,
        'page' => $n > 1 ? (string) $n : '', 'apercu' => $preview ? $token : ''], 'strlen');
    return '/grand-bazar/' . ($query ? '?' . http_build_query($query) : '');
};
$filtered = $q !== '' || $shop !== '' || $cat !== '';
$count = count($data['products']);

saas_page_start(GRAND_BAZAR_NAME . ' — ' . $cfg['name'], 'Toutes les trouvailles des boutiques de ' . $cfg['name'] . ' réunies au même endroit.', 'bazar');
?>
<style>
  .bz-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 18px; }
  .bz-card { position: relative; display: flex; flex-direction: column; background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius); overflow: hidden; }
  .bz-card:hover { box-shadow: var(--shadow); border-color: var(--accent); }
  .bz-ph { position: relative; aspect-ratio: 4 / 5; background: var(--surface-2); display: grid; place-items: center; font-family: var(--display); font-size: 2.4rem; color: var(--ink-soft); }
  .bz-ph img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
  .bz-badge { position: absolute; top: 10px; left: 10px; background: var(--accent); color: var(--accent-ink); font-size: .72rem; font-weight: 700; text-transform: uppercase; padding: 3px 9px; border-radius: 999px; }
  .bz-body { display: flex; flex-direction: column; gap: 3px; padding: 12px 14px 14px; flex: 1; }
  .bz-body h3 { margin: 0; font-size: 1rem; line-height: 1.3; }
  .bz-body h3 a { text-decoration: none; } .bz-body h3 a::after { content: ""; position: absolute; inset: 0; }
  .bz-by { position: relative; z-index: 1; width: fit-content; font-size: .82rem; color: var(--ink-soft); }
  .bz-price { margin-top: auto; padding-top: 8px; font-weight: 700; } .bz-price s { font-weight: 400; color: var(--ink-soft); margin-left: 6px; font-size: .9rem; }
  .bz-pager { display: flex; gap: 14px; justify-content: center; align-items: center; margin: 28px 0 0; }
  @media (max-width: 520px) { .bz-grid { grid-template-columns: repeat(2, 1fr); gap: 12px; } .bz-body { padding: 10px; } }
</style>
<div class="wrap">
  <div class="page-title"><p class="eyebrow">Toutes les boutiques</p><h1><?= saas_e(GRAND_BAZAR_NAME) ?></h1>
    <p class="lede"><?= $count ?> article<?= $count > 1 ? 's' : '' ?> de <?= count($shops) ?> boutique<?= count($shops) > 1 ? 's' : '' ?>. L'achat se fait dans la boutique qui vend la pièce.</p></div>
  <?php if (!$settings['published']): ?><p class="notice">Aperçu : le Grand Bazar n'est pas publié, seul ce lien permet de le voir.</p><?php endif; ?>

  <form class="filters" method="get" action="/grand-bazar/">
    <label>Recherche<input type="search" name="q" value="<?= saas_e($q) ?>" placeholder="Un objet, une matière, une boutique…"></label>
    <label>Boutique<select name="commerce"><option value="">Toutes</option>
      <?php foreach ($shops as $key => $s): ?><option value="<?= saas_e($key) ?>"<?= $shop === (string) $key ? ' selected' : '' ?>><?= saas_e($s['name']) ?> (<?= (int) $s['count'] ?>)</option><?php endforeach; ?></select></label>
    <label>Univers<select name="cat"><option value="">Tous</option>
      <?php foreach ($cats as $label => $n): ?><option value="<?= saas_e($label) ?>"<?= $cat === (string) $label ? ' selected' : '' ?>><?= saas_e($label) ?> (<?= (int) $n ?>)</option><?php endforeach; ?></select></label>
    <label>Trier par<select name="tri"><?php foreach ($sorts as $k => $label): ?><option value="<?= $k ?>"<?= $sort === $k ? ' selected' : '' ?>><?= saas_e($label) ?></option><?php endforeach; ?></select></label>
    <?php if ($preview): ?><input type="hidden" name="apercu" value="<?= saas_e($token) ?>"><?php endif; ?>
    <button class="btn" type="submit">Filtrer</button>
    <?php if ($filtered): ?><a class="btn ghost" href="<?= $preview ? '/grand-bazar/?apercu=' . saas_e($token) : '/grand-bazar/' ?>">Effacer</a><?php endif; ?>
  </form>

  <?php if ($visible): ?>
    <?php if ($filtered): ?><p class="lede"><?= $total ?> résultat<?= $total > 1 ? 's' : '' ?></p><?php endif; ?>
    <div class="bz-grid">
      <?php foreach ($visible as $p): $s = $shops[$p['shop']]; $promo = $p['promo_price'] !== ''; ?>
        <article class="bz-card">
          <div class="bz-ph"><?php if ($p['photo'] !== ''): ?><img src="<?= saas_e($p['photo']) ?>" alt="" loading="lazy"><?php else: ?><?= saas_e(mb_strtoupper(mb_substr($p['name'], 0, 1))) ?><?php endif; ?>
            <?php if ($p['badge'] !== ''): ?><span class="bz-badge"><?= saas_e($p['badge']) ?></span><?php endif; ?></div>
          <div class="bz-body">
            <h3><a href="<?= saas_e($p['url']) ?>"><?= saas_e($p['name']) ?></a></h3>
            <a class="bz-by" href="<?= saas_e($s['url']) ?>"><?= saas_e($s['name']) ?></a>
            <?php if ($p['price'] !== '' || $promo): ?><span class="bz-price"><?= saas_e($promo ? $p['promo_price'] : $p['price']) ?><?php if ($promo && $p['price'] !== ''): ?><s><?= saas_e($p['price']) ?></s><?php endif; ?></span><?php endif; ?>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
    <?php if ($pages > 1): ?>
      <nav class="bz-pager" aria-label="Pagination">
        <?php if ($page > 1): ?><a class="btn ghost" href="<?= saas_e($url($page - 1)) ?>">← Précédent</a><?php endif; ?>
        <span>Page <?= $page ?> sur <?= $pages ?></span>
        <?php if ($page < $pages): ?><a class="btn ghost" href="<?= saas_e($url($page + 1)) ?>">Suivant →</a><?php endif; ?>
      </nav>
    <?php endif; ?>
  <?php else: ?>
    <p class="empty"><?= $filtered ? 'Aucun article ne correspond à cette recherche.' : 'Aucun article dans le Grand Bazar pour le moment.' ?></p>
  <?php endif; ?>
</div>
<?php saas_page_end(); ?>
