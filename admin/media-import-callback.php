<?php
// Retour de Facebook après « Connecter Facebook / Instagram » (relayé par /oauth/callback.php) : lit les publications
// de la page et du compte Instagram, les garde en session, oublie le jeton.
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/media-import.php';
require_admin();

$claims = oauth_verify_any((string) ($_GET['a'] ?? ''));
$mine = $_SESSION['media_oauth'] ?? null;
unset($_SESSION['media_oauth']);

try {
    // Justificatif destiné à cette boutique, répondant à la demande lancée depuis CETTE session, une seule fois.
    if (!$claims || ($claims['c'] ?? '') !== 'media'
        || strtolower((string) ($claims['aud'] ?? '')) !== strtolower(oauth_return_base())
        || !is_array($mine) || !hash_equals((string) $mine['nonce'], (string) ($claims['n'] ?? '')) || time() - (int) $mine['at'] > 900) {
        throw new RuntimeException('La connexion n\'a pas pu être vérifiée : recommencez.');
    }
    if (!empty($claims['err'])) throw new RuntimeException((string) $claims['err']);
    $creds = mi_meta_creds();
    if (!$creds) throw new RuntimeException('La connexion à Facebook n\'est plus configurée.');

    @set_time_limit(120);
    $found = mi_meta_fetch(mi_meta_token((string) ($claims['code'] ?? ''), $creds));
    $_SESSION['media_import'] = ['items' => $found['items'], 'from' => $found['accounts'], 'done' => []];
    flash_set($found['items']
        ? count($found['items']) . ' publication(s) trouvée(s). Cochez celles à reprendre.'
        : 'Aucune photo publiée trouvée sur ce compte.', $found['items'] ? 'ok' : 'error');
} catch (RuntimeException $e) {
    error_log('import photos (Meta) : ' . $e->getMessage());
    flash_set($e->getMessage(), 'error');
}

header('Location: /admin/media-import.php', true, 303);
exit;
