<?php
// Annuaire public des marchands d'une galerie : /galerie/<identifiant>/marchands/ (voir includes/gallery-merchants.php). Recherche et filtres
// dans le navigateur ; sans JavaScript, toutes les fiches restent lisibles.
require_once __DIR__ . '/../includes/galleries.php';
require_once __DIR__ . '/../includes/gallery-offers.php';
require_once __DIR__ . '/../includes/gallery-types.php';
require_once __DIR__ . '/../includes/gallery-merchants.php';

$e = static fn ($s): string => htmlspecialchars((string) ($s ?? ''), ENT_QUOTES, 'UTF-8');
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$origin = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
$slug = strtolower((string) ($_GET['g'] ?? ''));

$gallery = gallery_slug_valid($slug) ? gallery_load($slug) : null;
$preview = $gallery && hash_equals(gallery_preview_token($gallery), (string) ($_GET['apercu'] ?? ''));
$directory = $gallery ? gmd_load($slug) : ['published' => false, 'merchants' => []];
if (!$gallery || !$directory['merchants'] || (!$preview && (!go_is_live($gallery) || !$directory['published']))) {
    http_response_code(404);
    header('X-Robots-Tag: noindex, nofollow');
    echo '<!DOCTYPE html><html lang="fr"><meta charset="utf-8"><title>Annuaire introuvable</title><p>Cet annuaire n’existe pas ou n’est pas encore publié. <a href="/galerie/">Voir les galeries</a></p></html>';
    return;
}

$consents = gmd_consents($slug);
$anchors = gmd_anchors($directory['merchants']);
$merchants = [];
foreach ($directory['merchants'] as $i => $m) {
    $authorized = isset($consents[gmd_id($m)]);
    $merchants[] = gmd_publishable($m, $authorized) + ['anchor' => $anchors[$i], 'authorized' => $authorized];
}
$canSignup = is_file(__DIR__ . '/../inscription/index.php') && !empty($gallery['published']);
usort($merchants, static fn (array $a, array $b): int => strnatcmp(gallery_slugify($a['name']), gallery_slugify($b['name'])));

// Valeurs proposées par chaque filtre, avec leur effectif.
$facets = [];
foreach (GMD_FACETS as $key => $label) {
    $counts = [];
    foreach ($merchants as $m) foreach ($m[$key] as $value) $counts[$value] = ($counts[$value] ?? 0) + 1;
    if (!$counts) continue;
    if ($key === 'days') {
        $week = ['Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi', 'Dimanche'];
        uksort($counts, static fn ($a, $b) => (int) array_search($a, $week, true) <=> (int) array_search($b, $week, true));
    } else {
        ksort($counts, SORT_NATURAL | SORT_FLAG_CASE);
    }
    $facets[$key] = ['label' => $label, 'counts' => $counts];
}

$theme = gallery_theme($gallery);
$accent = $gallery['accent'];
$vocab = gt_of($gallery)['vocab'];
$members = (string) ($vocab['members'] ?? 'marchands');
$withSite = count(array_filter($merchants, static fn (array $m): bool => $m['site'] !== ''));
$home = gallery_public_url($gallery, $origin) . ($preview ? '?apercu=' . rawurlencode(gallery_preview_token($gallery)) : '');
$title = 'Annuaire des ' . $members . ' — ' . $gallery['name'];
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($title) ?></title>
<meta name="description" content="<?= $e(count($merchants) . ' ' . $members . ' de ' . $gallery['name'] . ' : quartier, emplacement, spécialités.') ?>">
<?php if ($preview): ?><meta name="robots" content="noindex, nofollow"><?php endif; ?>
<link href="/assets/fonts.css" rel="stylesheet">
<?php if ($theme['fonts'] !== ''): ?><link href="<?= $e($theme['fonts']) ?>" rel="stylesheet"><?php endif; ?>
<style>
  :root { --accent: <?= $e($accent) ?>; --bg: #f7f3ec; --surface: #fff; --surface-2: #efe9de; --ink: #221f1a; --ink-soft: #6a6459; --line: #ddd4c5; --display: 'Fraunces', Georgia, serif; --body: 'Archivo', system-ui, sans-serif; }
  <?php if ($theme['allow_dark']): ?>@media (prefers-color-scheme: dark) { :root { --bg: #17140f; --surface: #221e18; --surface-2: #2c2720; --ink: #f1ebe0; --ink-soft: #a89f90; --line: #3a342b; } }<?php endif; ?>
  * { box-sizing: border-box; }
  body { margin: 0; background: var(--bg); color: var(--ink); font-family: var(--body); line-height: 1.5; }
  a { color: inherit; } :focus-visible { outline: 3px solid var(--accent); outline-offset: 2px; }
  .wrap { width: min(1200px, 100% - 32px); margin-inline: auto; }
  header { padding: 28px 0 8px; } header p { margin: 0 0 6px; color: var(--ink-soft); }
  h1 { font-family: var(--display); font-size: clamp(1.7rem, 4vw, 2.6rem); line-height: 1.1; margin: 0 0 6px; }
  .layout { display: grid; grid-template-columns: 250px minmax(0, 1fr); gap: 24px; align-items: start; padding: 14px 0 40px; }
  aside { position: sticky; top: 12px; max-height: calc(100vh - 24px); overflow: auto; background: var(--surface); border: 1px solid var(--line); border-radius: 14px; padding: 14px; }
  aside summary { display: none; }
  fieldset { border: 0; border-top: 1px solid var(--line); margin: 14px 0 0; padding: 10px 0 0; }
  legend { font-weight: 700; font-size: .9rem; float: left; width: 100%; margin-bottom: 6px; } legend + * { clear: both; }
  fieldset label { display: flex; gap: 8px; align-items: baseline; font-size: .9rem; padding: 3px 0; cursor: pointer; }
  fieldset label span { margin-left: auto; color: var(--ink-soft); font-size: .8rem; font-variant-numeric: tabular-nums; }
  input[type=search], select { font: inherit; width: 100%; padding: 9px 11px; border: 1px solid var(--line); border-radius: 10px; background: var(--bg); color: var(--ink); }
  input[type=checkbox] { accent-color: var(--accent); }
  .bar { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; margin: 0 0 14px; }
  .bar p { margin: 0; color: var(--ink-soft); } .bar select { width: auto; }
  button { font: inherit; font-weight: 600; border: 1px solid var(--line); background: transparent; color: var(--ink); border-radius: 10px; padding: 8px 14px; cursor: pointer; }
  .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(250px, 1fr)); gap: 16px; }
  .m { display: flex; flex-direction: column; background: var(--surface); border: 1px solid var(--line); border-radius: 14px; overflow: hidden; }
  .m img { display: block; width: 100%; aspect-ratio: 16 / 10; object-fit: cover; object-position: top; border-bottom: 1px solid var(--line); }
  .m .in { padding: 12px 14px 14px; display: flex; flex-direction: column; gap: 6px; flex: 1; }
  .m h2 { font-family: var(--display); font-size: 1.12rem; line-height: 1.25; margin: 0; overflow-wrap: anywhere; }
  .m .where { margin: 0; font-size: .85rem; color: var(--ink-soft); } .m .desc { margin: 0; font-size: .9rem; overflow-wrap: anywhere; display: -webkit-box; -webkit-line-clamp: 6; -webkit-box-orient: vertical; overflow: hidden; }
  .tags { display: flex; flex-wrap: wrap; gap: 5px; margin: 0; padding: 0; list-style: none; }
  .tags li { background: var(--surface-2); border-radius: 999px; padding: 2px 9px; font-size: .76rem; }
  .links { display: flex; flex-wrap: wrap; gap: 4px 14px; margin: auto 0 0; padding-top: 6px; font-size: .88rem; font-weight: 600; }
  .empty { display: none; padding: 40px 16px; text-align: center; border: 1px dashed var(--line); border-radius: 14px; color: var(--ink-soft); }
  .m { scroll-margin-top: 12px; } .m:target { outline: 3px solid var(--accent); }
  [hidden] { display: none !important; }
  @media (max-width: 800px) {
    .layout { grid-template-columns: 1fr; }
    aside { position: static; max-height: none; }
    aside summary { display: list-item; font-weight: 700; cursor: pointer; } aside details[open] summary { margin-bottom: 10px; }
  }
  <?= $theme['css'] ?>
  body { font-family: var(--body); } h1, h2 { font-family: var(--display); }
</style>
</head>
<body>
<header class="wrap">
  <p><a href="<?= $e($home) ?>">← <?= $e($gallery['name']) ?></a><?= $directory['published'] ? '' : ' · aperçu non publié' ?></p>
  <h1>Annuaire des <?= $e($members) ?></h1>
  <p><?= count($merchants) ?> <?= $e($members) ?><?= $withSite ? ', dont ' . $withSite . ' avec un site web' : '' ?>.</p>
  <?php if ($canSignup): ?><p>Vous êtes sur cette liste ? <a href="/inscription/?galerie=<?= $e($slug) ?>">Créez votre compte</a> pour afficher votre présentation et vos liens.</p><?php endif; ?>
</header>
<main class="wrap layout">
  <aside aria-label="Filtres">
  <details id="filtres" open>
    <summary>Filtres</summary>
    <input type="search" id="q" placeholder="Nom, objet, emplacement…" aria-label="Rechercher">
    <?php if ($withSite): ?>
    <fieldset>
      <legend>En ligne</legend>
      <label><input type="checkbox" data-facet="web" value="1"> Avec un site web <span><?= $withSite ?></span></label>
    </fieldset>
    <?php endif; ?>
    <?php foreach ($facets as $key => $facet): ?>
      <fieldset>
        <legend><?= $e($facet['label']) ?></legend>
        <?php foreach ($facet['counts'] as $value => $count): ?>
          <label><input type="checkbox" data-facet="<?= $e($key) ?>" value="<?= $e($value) ?>"> <?= $e($value) ?> <span><?= (int) $count ?></span></label>
        <?php endforeach; ?>
      </fieldset>
    <?php endforeach; ?>
  </details>
  </aside>
  <section aria-label="<?= $e(ucfirst($members)) ?>">
    <div class="bar">
      <p id="count" role="status"><?= count($merchants) ?> résultats</p>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <button type="button" id="reset" hidden>Effacer les filtres</button>
        <select id="sort" aria-label="Trier">
          <option value="name">Par ordre alphabétique</option>
          <option value="place">Par emplacement</option>
          <option value="web">Sites web d’abord</option>
        </select>
      </div>
    </div>
    <div class="grid" id="list">
      <?php foreach ($merchants as $i => $m):
          $data = ['web' => $m['site'] !== '' ? ['1'] : []];
          foreach (array_keys($facets) as $key) $data[$key] = $m[$key];
          $text = implode(' ', array_merge([$m['name'], $m['desc']], $m['places'], $m['goods'], $m['types'], $m['quarter']));
          $where = implode(' · ', array_filter([implode(', ', $m['quarter']), $m['places'] ? 'emplacement ' . implode(', ', $m['places']) : '']));
          $link = static fn (string $url, string $label): string => $url === '' ? '' : '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener noreferrer nofollow">' . $label . '</a>';
      ?>
        <article class="m" id="<?= $e($m['anchor']) ?>" data-f="<?= $e(json_encode($data, JSON_UNESCAPED_UNICODE)) ?>" data-text="<?= $e(mb_strtolower($text)) ?>" data-name="<?= $i ?>" data-place="<?= $e($m['places'][0] ?? '') ?>">
          <?php if ($m['shot'] !== ''): ?>
            <?php if ($m['site'] !== ''): ?><a href="<?= $e($m['site']) ?>" target="_blank" rel="noopener noreferrer nofollow"><?php endif; ?>
            <img src="/<?= $e($m['shot']) ?>" alt="Aperçu du site de <?= $e($m['name']) ?>" loading="lazy" width="640" height="400">
            <?php if ($m['site'] !== ''): ?></a><?php endif; ?>
          <?php endif; ?>
          <div class="in">
            <h2><?= $e($m['name']) ?></h2>
            <?php if ($where !== ''): ?><p class="where"><?= $e($where) ?></p><?php endif; ?>
            <?php if ($m['desc'] !== ''): ?><p class="desc"><?= $e($m['desc']) ?></p><?php endif; ?>
            <?php if ($tags = array_merge($m['goods'], $m['eras'])): ?><ul class="tags"><?php foreach (array_slice($tags, 0, 8) as $tag): ?><li><?= $e($tag) ?></li><?php endforeach; ?><?= count($tags) > 8 ? '<li>+' . (count($tags) - 8) . '</li>' : '' ?></ul><?php endif; ?>
            <?php if ($m['days']): ?><p class="where">Ouvert : <?= $e(implode(', ', $m['days'])) ?></p><?php endif; ?>
            <?php if ($links = $link($m['site'], 'Site web') . $link($m['instagram'], 'Instagram') . $link($m['facebook'], 'Facebook')): ?><p class="links"><?= $links ?></p><?php endif; ?>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
    <p class="empty" id="empty">Aucun résultat : retirez un filtre.</p>
  </section>
</main>
<script>
(() => {
  const list = document.getElementById('list'), cards = [...list.children], boxes = [...document.querySelectorAll('input[data-facet]')];
  const q = document.getElementById('q'), sort = document.getElementById('sort'), reset = document.getElementById('reset');
  const fold = s => s.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
  const rows = cards.map(el => ({ el, f: JSON.parse(el.dataset.f), text: fold(el.dataset.text), name: +el.dataset.name, place: el.dataset.place }));
  const natural = new Intl.Collator('fr', { numeric: true });
  function apply() {
    const chosen = {};
    boxes.filter(b => b.checked).forEach(b => (chosen[b.dataset.facet] ||= []).push(b.value));
    const needle = fold(q.value.trim());
    let n = 0;
    for (const r of rows) {
      const ok = (!needle || r.text.includes(needle)) && Object.entries(chosen).every(([k, values]) => values.some(v => (r.f[k] || []).includes(v)));
      r.el.hidden = !ok;
      if (ok) n++;
    }
    document.getElementById('count').textContent = n + (n > 1 ? ' résultats' : ' résultat');
    document.getElementById('empty').style.display = n ? 'none' : 'block';
    reset.hidden = !needle && !Object.keys(chosen).length;
  }
  function order() {
    const by = {
      name: (a, b) => a.name - b.name,
      place: (a, b) => (!a.place - !b.place) || natural.compare(a.place, b.place) || a.name - b.name,
      web: (a, b) => b.f.web.length - a.f.web.length || a.name - b.name,
    }[sort.value];
    [...rows].sort(by).forEach(r => list.appendChild(r.el));
  }
  boxes.forEach(b => b.addEventListener('change', apply));
  q.addEventListener('input', apply);
  sort.addEventListener('change', order);
  reset.addEventListener('click', () => { boxes.forEach(b => b.checked = false); q.value = ''; apply(); });
  if (matchMedia('(max-width: 800px)').matches) document.getElementById('filtres').open = false;
  apply();
})();
</script>
</body>
</html>
