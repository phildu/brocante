<?php
// Mes boutiques : la boutique principale et ses boutiques connexes (includes/shop-family.php). Création d'une boutique
// rattachée et passage d'une administration à l'autre, réservés au compte principal.
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/legal.php';
require_once __DIR__ . '/../includes/shop-family.php';
require_admin();

$slug = tenant_slug();
$isMain = (admin_session()['id'] ?? null) === null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    admin_csrf_check();
    if (!$isMain) {
        flash_set('Seul le compte principal de la boutique peut gérer les boutiques connexes.', 'error');
    } elseif (($_POST['action'] ?? '') === 'switch') {
        $url = family_switch_url($slug, (string) ($_POST['shop'] ?? ''));
        if ($url !== null) {
            header('Location: ' . $url, true, 303);
            exit;
        }
        flash_set('Boutique introuvable.', 'error');
    } elseif (($_POST['action'] ?? '') === 'create') {
        try {
            $legal = [];
            foreach (['company', 'siret', 'email', 'phone', 'director', 'kind'] as $field) $legal[$field] = legal_get($field);
            $content = get_content();
            $contact = ['address' => $content['contact_address'] ?? '', 'hours' => $content['contact_hours'] ?? '', 'delivery' => $content['contact_delivery'] ?? ''];
            $created = family_create($slug, $_POST, appearance_saved(), $legal, $contact);
            flash_set('Boutique « ' . tenant_load($created)['name'] . ' » créée. Ouvrez son administration pour ajouter ses articles.');
        } catch (InvalidArgumentException $e) {
            flash_set($e->getMessage(), 'error');
        } catch (Throwable $e) {
            error_log('Boutique connexe : ' . $e->getMessage());
            flash_set("La boutique n'a pas pu être créée.", 'error');
        }
    }
    header('Location: /admin/boutiques.php');
    exit;
}

$flash = flash_get();
$content = get_content();
$members = family_members($slug);
$root = (string) array_key_first($members);
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Mes boutiques — <?= h($content['site_name']) ?></title>
<?= tenant_head_html() ?>
<link rel="stylesheet" href="/assets/style.css">
</head>
<body>
<?php include __DIR__ . '/../includes/icons.php'; ?>
<?php $adminNav = 'boutiques'; include __DIR__ . '/../includes/admin-nav.php'; ?>
<main>
<section class="tight">
  <div class="wrap">
    <p class="eyebrow">Boutique</p>
    <h1 style="font-size:1.8rem;margin:12px 0;">Mes boutiques</h1>
    <?php if ($flash): ?><p class="publish-status" data-kind="<?= h($flash['kind']) ?>" role="status"><?= h($flash['message']) ?></p><?php endif; ?>
    <p class="hint" style="max-width:720px;">Chaque boutique a son catalogue, ses réglages, son design, son panier et ses paiements. Un bandeau « Nos boutiques » permet aux visiteurs de passer de l'une à l'autre.</p>

    <?php foreach ($members as $key => $shop): ?>
      <div class="admin-block" style="max-width:720px;margin-top:14px;">
        <h2 style="font-size:1.15rem;margin:0 0 4px;"><?= h($shop['name']) ?></h2>
        <p class="hint" style="margin:0 0 10px;"><?= $key === $root ? 'Boutique principale' : 'Boutique connexe' ?><?= $key === $slug ? ' · vous y êtes' : '' ?></p>
        <p style="display:flex;gap:8px;flex-wrap:wrap;margin:0;">
          <a class="btn" href="<?= h(family_shop_url($shop)) ?>/index.php" target="_blank" rel="noopener">Voir la boutique</a>
          <?php if ($key !== $slug && $isMain): ?>
            <form method="post">
              <input type="hidden" name="csrf" value="<?= h(admin_csrf_token()) ?>">
              <input type="hidden" name="action" value="switch">
              <input type="hidden" name="shop" value="<?= h($key) ?>">
              <button type="submit" class="btn btn-primary">Administrer</button>
            </form>
          <?php endif; ?>
        </p>
      </div>
    <?php endforeach; ?>

    <?php if ($isMain && $root === $slug && count($members) <= SHOP_FAMILY_MAX_CHILDREN): ?>
      <div class="admin-block" style="max-width:720px;margin-top:28px;">
        <h2 style="font-size:1.2rem;margin:0 0 6px;">Ajouter une boutique connexe</h2>
        <p class="hint" style="margin-top:0;">Votre identifiant, votre mot de passe, vos coordonnées et vos mentions légales sont repris. Le paiement et la livraison sont à régler dans la nouvelle boutique.</p>
        <form method="post" autocomplete="off" style="margin-top:14px;">
          <input type="hidden" name="csrf" value="<?= h(admin_csrf_token()) ?>">
          <input type="hidden" name="action" value="create">
          <div class="field">
            <label for="fam-name">Nom de la boutique</label>
            <input type="text" id="fam-name" name="name" maxlength="80" required placeholder="La discothèque de Naty">
          </div>
          <div class="field">
            <label for="fam-cat">Rayons, séparés par des virgules</label>
            <input type="text" id="fam-cat" name="categories" maxlength="300" placeholder="Vinyles, CD, Cassettes">
          </div>
          <div class="field">
            <label for="fam-design">Design</label>
            <select id="fam-design" name="design">
              <option value="copy">Le même que cette boutique</option>
              <?php foreach (SHOP_TEMPLATES as $tplKey => $tpl): ?>
                <option value="<?= h($tplKey) ?>">Modèle « <?= h($tpl['label']) ?> »</option>
              <?php endforeach; ?>
            </select>
          </div>
          <button type="submit" class="btn btn-primary">Créer la boutique</button>
        </form>
      </div>
    <?php elseif ($root !== $slug): ?>
      <p class="hint" style="margin-top:20px;">Pour ajouter une boutique, passez par votre boutique principale.</p>
    <?php endif; ?>
  </div>
</section>
</main>
</body>
</html>
