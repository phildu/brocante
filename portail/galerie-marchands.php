<?php
// Annuaire des marchands d'une galerie : importer la liste (et les captures d'écran de leurs sites), la publier ou la retirer.
// Page publique : galerie/marchands.php ; stockage et import : includes/gallery-merchants.php.
//
// Accès : exploitant, ou administrateur de CETTE galerie (voir _galerie-layout.php).
require __DIR__ . '/_galerie-layout.php';
require_once PORTAIL_ROOT . '/includes/gallery-merchants.php';

$self = '/portail/galerie-marchands.php' . ($limited ? '' : '?g=' . urlencode($gaSlug));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'import') {
            $file = $_FILES['zip'] ?? null;
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
                throw new InvalidArgumentException("Le fichier n'a pas pu être envoyé (trop lourd pour le serveur ?).");
            }
            @set_time_limit(120);
            $r = gmd_import_zip($gaSlug, $file['tmp_name']);
            portail_flash($r['merchants'] . ' fiches importées, ' . $r['shots'] . ' captures.', 'ok');
        } elseif ($action === 'publish' || $action === 'unpublish') {
            $data = gmd_load($gaSlug);
            $data['published'] = $action === 'publish';
            if (!gmd_save($gaSlug, $data)) throw new RuntimeException('Enregistrement impossible.');
            portail_flash($data['published'] ? 'Annuaire publié.' : 'Annuaire retiré de la page publique.', 'ok');
        } elseif ($action === 'revoke') {
            if (!gmd_consent_revoke($gaSlug, (string) ($_POST['id'] ?? ''))) throw new RuntimeException('Enregistrement impossible.');
            portail_flash('Accord retiré : seules les informations de base restent publiées.', 'ok');
        } elseif ($action === 'delete') {
            gmd_delete_all($gaSlug);
            portail_flash('Annuaire supprimé.', 'ok');
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        portail_flash($e->getMessage(), 'error');
    }
    header('Location: ' . $self);
    exit;
}

$data = gmd_load($gaSlug);
$count = count($data['merchants']);
$consents = gmd_consents($gaSlug);
$names = [];
foreach ($data['merchants'] as $m) $names[gmd_id($m)] = $m['name'];
$publicUrl = '/galerie/' . rawurlencode($gaSlug) . '/marchands/' . ($data['published'] ? '' : '?apercu=' . rawurlencode(gallery_preview_token($gaGallery)));
$hidden = '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">' . ($limited ? '' : '<input type="hidden" name="g" value="' . e($gaSlug) . '">');

ga_head('Annuaire des marchands');
?>
    <section class="gcard">
      <h2>Annuaire des <?= e(gt_word($gaGallery, 'members')) ?></h2>
      <?php if ($count): ?>
        <p class="meta"><?= $count ?> fiches · <?= count(array_filter($data['merchants'], static fn (array $m): bool => $m['shot'] !== '')) ?> captures d’écran · <strong><?= $data['published'] ? 'publié' : 'non publié' ?></strong></p>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
          <a class="btn" href="<?= e($publicUrl) ?>" target="_blank" rel="noopener"><?= $data['published'] ? 'Voir la page' : 'Aperçu' ?> ↗</a>
          <form method="post"><?= $hidden ?><input type="hidden" name="action" value="<?= $data['published'] ? 'unpublish' : 'publish' ?>"><button class="btn<?= $data['published'] ? '' : ' btn-primary' ?>" type="submit"><?= $data['published'] ? 'Retirer de la page publique' : 'Publier' ?></button></form>
          <form method="post" onsubmit="return confirm('Supprimer l’annuaire et ses captures ?')"><?= $hidden ?><input type="hidden" name="action" value="delete"><button class="btn ghost" type="submit">Supprimer</button></form>
        </div>
      <?php else: ?>
        <p class="meta">Aucune fiche pour le moment. Importez votre liste : la page publique, avec recherche et filtres, reste cachée tant que vous ne la publiez pas.</p>
      <?php endif; ?>
    </section>
    <section class="gcard">
      <h2>Accords des <?= e(gt_word($gaGallery, 'members')) ?> (<?= count($consents) ?>)</h2>
      <p class="meta">Sans accord, seuls le nom, l’emplacement, les catégories et les jours sont publiés, ici comme sur le plan. Sur le plan, le logo et un lien (site ou Instagram) restent affichés. La présentation, l’image du site et les autres liens apparaissent quand le marchand l’autorise en créant son compte. Vérifiez que chaque accord vient bien de la bonne personne.</p>
      <?php foreach ($consents as $id => $c): ?>
        <form method="post" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin:8px 0 0"><?= $hidden ?><input type="hidden" name="action" value="revoke"><input type="hidden" name="id" value="<?= e($id) ?>">
          <span><strong><?= e($names[$id] ?? $id) ?></strong> — <?= e($c['email'] ?? '') ?>, le <?= e(date('d/m/Y', (int) ($c['at'] ?? 0))) ?></span>
          <button class="btn small ghost" type="submit">Retirer l’accord</button></form>
      <?php endforeach; ?>
    </section>
    <section class="gcard">
      <h2><?= $count ? 'Remplacer la liste' : 'Importer la liste' ?></h2>
      <p class="meta">Un fichier .zip contenant <code>annuaire.json</code> et, s’il y en a, les images dans <code>captures/</code> et <code>logos/</code>. Les e-mails et numéros de téléphone ne sont jamais affichés.</p>
      <form method="post" enctype="multipart/form-data">
        <?= $hidden ?><input type="hidden" name="action" value="import">
        <input type="file" name="zip" accept=".zip,application/zip" required>
        <p style="margin:12px 0 0"><button class="btn" type="submit">Importer</button></p>
      </form>
    </section>
<?php ga_foot(); ?>
