<?php
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/media-import.php';
require_admin();

$content = get_content();
$flash = flash_get();
$metaReady = mi_meta_creds() !== null;
$state = $_SESSION['media_import'] ?? null;
$items = $state['items'] ?? [];
$done = $state['done'] ?? [];
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Importer mes photos — <?= h($content['site_name']) ?></title>
<?= tenant_head_html() ?>
<link rel="stylesheet" href="/assets/style.css">
<style>
  .mi-sources { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 16px; margin-top: 18px; }
  .mi-sources .admin-block { margin: 0; }
  .mi-sources h2 { font-size: 1.05rem; margin: 0 0 8px; }
  .mi-sources input[type=url], .mi-sources input[type=text] { width: 100%; margin-bottom: 10px; }
  .mi-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(160px, 1fr)); gap: 12px; margin-top: 14px; }
  .mi-item { position: relative; border: 2px solid var(--line); background: var(--surface); cursor: pointer; display: block; }
  .mi-item img { width: 100%; aspect-ratio: 1; object-fit: cover; display: block; }
  .mi-item input { position: absolute; top: 8px; left: 8px; width: 22px; height: 22px; }
  .mi-item:has(input:checked) { border-color: var(--ink); }
  .mi-item.is-done { opacity: .45; }
  .mi-item .mi-count { position: absolute; top: 8px; right: 8px; background: rgba(0,0,0,.7); color: #fff; font-size: .75rem; padding: 2px 7px; }
  .mi-item .mi-caption { display: block; padding: 6px 8px; font-size: .78rem; line-height: 1.35; height: 3.6em; overflow: hidden; }
  .mi-bar { position: sticky; bottom: 0; background: var(--surface); border: 1px solid var(--line); padding: 14px 16px; margin-top: 16px; display: flex; flex-wrap: wrap; gap: 12px 20px; align-items: center; }
</style>
</head>
<body>
<?php include __DIR__ . '/../includes/icons.php'; ?>
<?php $adminNav = 'import-medias'; include __DIR__ . '/../includes/admin-nav.php'; ?>
<main>
<section class="tight">
  <div class="wrap">
    <p class="eyebrow">Catalogue</p>
    <h1 style="font-size:1.8rem;margin:12px 0;">Importer mes photos</h1>
    <p class="hint">Reprenez les photos que vous avez déjà publiées, sans les refaire : cochez-les, puis créez vos fiches produits
      ou rangez-les dans la médiathèque. Les vidéos ne sont pas reprises.</p>

    <?php if ($flash): ?>
      <p class="publish-status" data-kind="<?= h($flash['kind']) ?>" style="margin:16px 0;"><?= h($flash['message']) ?></p>
    <?php endif; ?>

    <div class="mi-sources">
      <div class="admin-block">
        <h2>Facebook et Instagram</h2>
        <?php if ($metaReady): ?>
          <p class="hint">Connectez le compte Facebook qui gère la page de votre commerce. Instagram est lu s'il s'agit d'un compte
            professionnel relié à cette page. Rien n'est publié et aucun mot de passe n'est conservé.</p>
          <form method="post" action="/admin/media-import-action.php">
            <?= shop_csrf_input() ?>
            <input type="hidden" name="action" value="connect">
            <button type="submit" class="btn btn-primary">Connecter Facebook / Instagram</button>
          </form>
        <?php else: ?>
          <p class="hint">La connexion directe n'est pas encore activée sur ce site (clés de l'application Facebook à renseigner
            dans la connexion sociale).</p>
        <?php endif; ?>
        <details style="margin-top:12px;">
          <summary>Compte personnel, ou pas de page ?</summary>
          <p class="hint">Dans Instagram ou Facebook, ouvrez « Espace Comptes » → « Télécharger vos informations », puis
            déposez le dossier des photos (ou le zip) dans <a href="/admin/batch-import.php">Import par lot</a>.</p>
        </details>
      </div>

      <div class="admin-block">
        <h2>Ma boutique ou mon site actuel</h2>
        <p class="hint">Adresse de l'accueil pour une boutique Shopify ou WooCommerce (tout le catalogue), sinon adresse de la
          page qui montre vos produits.</p>
        <form method="post" action="/admin/media-import-action.php">
          <?= shop_csrf_input() ?>
          <input type="hidden" name="action" value="site">
          <input type="text" name="url" inputmode="url" placeholder="https://www.ma-boutique.fr" required aria-label="Adresse du site">
          <button type="submit" class="btn btn-primary">Chercher les photos</button>
        </form>
        <p class="hint" style="margin-top:10px;">Pour reprendre aussi les prix et les stocks, voyez
          <a href="/admin/connectors.php">Boutiques connectées</a>.</p>
      </div>
    </div>

    <?php if ($items): ?>
      <h2 style="font-size:1.2rem;margin:28px 0 6px;"><?= count($items) ?> publication<?= count($items) > 1 ? 's' : '' ?></h2>
      <p class="hint"><?= h(implode(' · ', $state['from'] ?? [])) ?></p>
      <p style="display:flex;gap:10px;flex-wrap:wrap;">
        <button type="button" class="btn-small" id="mi-all">Tout cocher</button>
        <button type="button" class="btn-small" id="mi-none">Tout décocher</button>
      </p>

      <div class="mi-grid">
        <?php foreach ($items as $it): ?>
          <label class="mi-item<?= isset($done[$it['id']]) ? ' is-done' : '' ?>">
            <input type="checkbox" value="<?= h($it['id']) ?>"<?= isset($done[$it['id']]) ? ' disabled' : '' ?>>
            <img src="<?= h($it['images'][0]) ?>" alt="" loading="lazy" referrerpolicy="no-referrer">
            <?php if (count($it['images']) > 1): ?><span class="mi-count"><?= count($it['images']) ?> photos</span><?php endif; ?>
            <span class="mi-caption"><?= h(MI_SOURCES[$it['source']]) ?><?= $it['date'] ? ' · ' . h(date('d/m/Y', $it['date'])) : '' ?>
              <?= isset($done[$it['id']]) ? ' · déjà importée' : '' ?><br><?= h(mb_substr($it['caption'], 0, 90)) ?></span>
          </label>
        <?php endforeach; ?>
      </div>

      <div class="mi-bar">
        <label><input type="radio" name="mi-dest" value="batch" checked> Créer des fiches produits (une publication = une pièce)</label>
        <label><input type="radio" name="mi-dest" value="media"> Ranger dans la médiathèque</label>
        <label><input type="checkbox" id="mi-rights"> Ces photos sont les miennes (ou j'ai le droit de les utiliser)</label>
        <button type="button" class="btn btn-primary" id="mi-import" disabled>Importer</button>
        <span id="mi-status" role="status"></span>
      </div>
      <form method="post" action="/admin/media-import-action.php" style="margin-top:12px;">
        <?= shop_csrf_input() ?>
        <input type="hidden" name="action" value="clear">
        <button type="submit" class="btn-small">Vider cette liste</button>
      </form>

      <script>
      (function () {
        var boxes = Array.prototype.slice.call(document.querySelectorAll('.mi-item input'));
        var button = document.getElementById('mi-import');
        var rights = document.getElementById('mi-rights');
        var status = document.getElementById('mi-status');
        var token = <?= json_encode(shop_csrf_token()) ?>;
        var busy = false;

        function selected() { return boxes.filter(function (b) { return b.checked && !b.disabled; }); }
        function refresh() {
          var n = selected().length;
          button.textContent = n ? 'Importer (' + n + ')' : 'Importer';
          button.disabled = busy || !n || !rights.checked;
        }
        function setAll(on) { boxes.forEach(function (b) { if (!b.disabled) b.checked = on; }); refresh(); }

        document.getElementById('mi-all').onclick = function () { setAll(true); };
        document.getElementById('mi-none').onclick = function () { setAll(false); };
        boxes.concat([rights]).forEach(function (b) { b.addEventListener('change', refresh); });

        button.onclick = async function () {
          var list = selected();
          var dest = document.querySelector('input[name="mi-dest"]:checked').value;
          var ok = 0, errors = [];
          busy = true; refresh();
          for (var i = 0; i < list.length; i++) {
            status.textContent = 'Import ' + (i + 1) + ' / ' + list.length + '…';
            var body = new FormData();
            body.append('action', 'import');
            body.append('csrf_token', token);
            body.append('id', list[i].value);
            body.append('dest', dest);
            body.append('rights', '1');
            try {
              var res = await fetch('/admin/media-import-action.php', { method: 'POST', body: body, headers: { Accept: 'application/json' } });
              var json = await res.json();
              if (!json.ok) throw new Error(json.error);
              ok++;
              list[i].checked = false;
              list[i].disabled = true;
              list[i].closest('.mi-item').classList.add('is-done');
            } catch (e) {
              errors.push(e.message || 'Envoi interrompu.');
            }
          }
          busy = false; refresh();
          if (ok && !errors.length) {
            location.href = dest === 'media' ? '/admin/media.php' : '/admin/batch-import.php';
            return;
          }
          status.textContent = ok + ' importée(s), ' + errors.length + ' en échec : ' + errors[0];
        };
        refresh();
      })();
      </script>
    <?php endif; ?>
  </div>
</section>
</main>
</body>
</html>
