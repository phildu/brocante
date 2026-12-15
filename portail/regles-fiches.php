<?php
// Règles des fiches (réservé à l'exploitant) : prix affiché d'après le mini et le maxi, traitement des photos, échelle optionnelle.
// Valables pour toutes les boutiques du serveur. Logique : includes/fiche-rules.php.
require __DIR__ . '/_bootstrap.php';
require_once PORTAIL_ROOT . '/includes/fiche-rules.php';
require_once PORTAIL_ROOT . '/includes/saas-events.php';

if (defined('GA_LIMITED')) { header('Location: /portail/galerie-tableau.php'); exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'reset') {
        $ok = fiche_rules_save(fiche_rules_defaults());
        $note = 'Règles des fiches : valeurs d’origine rétablies';
    } else {
        $ok = fiche_rules_save($_POST);
        $note = 'Règles des fiches mises à jour (prix, photos, échelle)';
    }
    if ($ok) saas_event('config_changed', ['note' => $note, 'actor' => 'exploitant']);
    portail_flash($ok ? 'Enregistré : les règles s’appliquent à toutes les boutiques.' : 'Impossible d’écrire data/saas/fiche-rules.json (droits du dossier data).', $ok ? 'ok' : 'error');
    header('Location: /portail/regles-fiches.php');
    exit;
}

$r = fiche_rules();
$flash = portail_flash();
$examples = [[25, 35], [25, 40], [50, 80], [8, 14], [30, 50]];
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Règles des fiches — Portail</title>
<link href="/assets/fonts.css" rel="stylesheet">
<link rel="stylesheet" href="/portail/portail.css">
<link rel="stylesheet" href="/portail/admin.css?v=2">
<style>
  .rf-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 10px; max-width: 760px; }
  .rf-ex { display: flex; gap: 8px; flex-wrap: wrap; margin: 8px 0 0; }
  .rf-ex span { border: 1px solid var(--line); border-radius: 8px; padding: 4px 10px; font-size: .88rem; }
  textarea.rf-prompt { width: 100%; max-width: 760px; min-height: 130px; }
</style>
</head>
<body>
<div class="app">
<?php portail_page_start([
    'title' => 'Règles des fiches',
    'eyebrow' => 'Boutiques',
    'desc' => 'Prix affiché, traitement des photos et échelle : les règles appliquées à toutes les boutiques.',
    'section' => 'Boutiques',
]); ?>

  <?php if ($flash): ?><p class="flash" data-kind="<?= e($flash['kind']) ?>" role="status"><?= e($flash['message']) ?></p><?php endif; ?>

  <form class="send" method="post" action="/portail/regles-fiches.php">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">

    <h2>Prix affiché</h2>
    <p class="hint">Chaque pièce a un mini et un maxi. Le prix affiché est leur moyenne, arrondie vers le bas : à l’euro sous le seuil, au pas indiqué à partir du seuil.
      Il se calcule quand on coche « Prix = moyenne arrondie » dans la fiche, ou quand une fourchette est enregistrée sans prix (API, import).</p>
    <div class="rf-grid">
      <label class="field">Arrondi sous le seuil (€)<input type="number" name="price_small_step" min="1" max="50" value="<?= (int) $r['price_small_step'] ?>"></label>
      <label class="field">Seuil (€)<input type="number" name="price_big_from" min="1" value="<?= (int) $r['price_big_from'] ?>"></label>
      <label class="field">Arrondi à partir du seuil (€)<input type="number" name="price_big_step" min="1" max="1000" value="<?= (int) $r['price_big_step'] ?>"></label>
    </div>
    <p class="hint" style="margin-top:10px;">Avec les règles enregistrées :</p>
    <p class="rf-ex"><?php foreach ($examples as [$a, $b]): ?><span><?= $a ?>–<?= $b ?> € → <strong><?= e(fiche_price_from_range($a, $b, $r)) ?></strong></span><?php endforeach; ?></p>

    <h2 style="margin-top:28px;">Photos</h2>
    <p class="hint">Chaîne appliquée à chaque pièce : packshot recentré sur fond blanc (objet complété s’il manque un morceau), puis mises en situation, puis seules les images traitées restent affichées.
      Le packshot se lance depuis la galerie de la pièce (type « Packshot recentré »).</p>
    <label class="field" style="max-width:760px;">Consigne du packshot (envoyée à l’IA d’image)
      <textarea class="rf-prompt" name="packshot_prompt" maxlength="2000"><?= e($r['packshot_prompt']) ?></textarea></label>
    <div class="rf-grid" style="margin-top:10px;">
      <label class="field">Mises en situation par pièce<input type="number" name="ambiance_count" min="0" max="4" value="<?= (int) $r['ambiance_count'] ?>"></label>
    </div>
    <label class="field" style="max-width:760px;">Décor des mises en situation suivantes (la première garde le décor automatique)
      <input type="text" name="ambiance_extra_scene" maxlength="300" value="<?= e($r['ambiance_extra_scene']) ?>"></label>
    <p><label><input type="checkbox" name="hide_shooting" value="1"<?= $r['hide_shooting'] ? ' checked' : '' ?>> Masquer les photos du shooting : seules les images traitées sont affichées</label></p>

    <h2 style="margin-top:28px;">Échelle</h2>
    <p><label><input type="checkbox" name="scale_optional" value="1"<?= $r['scale_optional'] ? ' checked' : '' ?>> Échelle optionnelle : la photo cotée n’apparaît sur la fiche que si la boutique coche « Afficher l’échelle » après l’avoir vérifiée (galerie de la pièce)</label></p>

    <div class="send-actions" style="margin-top:16px;">
      <button type="submit" class="btn btn-primary">Enregistrer</button>
      <button type="submit" name="action" value="reset" class="btn" onclick="return confirm('Rétablir les valeurs d’origine ?')">Rétablir les valeurs d’origine</button>
    </div>
  </form>
</div>
<script src="/assets/pwd-toggle.js" defer></script>
</body>
</html>
