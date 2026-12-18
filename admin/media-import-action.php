<?php
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/media-import.php';
require_admin();

const MI_PAGE = '/admin/media-import.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . MI_PAGE);
    exit;
}
shop_require_csrf();

$action = (string) ($_POST['action'] ?? '');

function mi_json(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    switch ($action) {
        case 'connect': {
            $creds = mi_meta_creds();
            if (!$creds) throw new RuntimeException('La connexion à Facebook n\'est pas encore configurée.');
            $nonce = bin2hex(random_bytes(16));
            $_SESSION['media_oauth'] = ['nonce' => $nonce, 'at' => time()];
            $state = oauth_sign(['n' => $nonce, 'o' => oauth_return_base(), 'p' => 'facebook', 'c' => 'media', 'm' => $creds['mode']], 600, $creds['sign']);
            header('Location: ' . mi_meta_authorize_url($creds, $state), true, 303);
            exit;
        }

        case 'site': {
            @set_time_limit(90);
            $url = trim((string) ($_POST['url'] ?? ''));
            $items = mi_site_fetch($url);
            $_SESSION['media_import'] = ['items' => $items, 'from' => [$url], 'done' => []];
            flash_set(count($items) . ' publication(s) trouvée(s). Cochez celles à reprendre.');
            break;
        }

        // Une publication par requête : pas de dépassement de délai, et la page affiche l'avancement.
        case 'import': {
            $state = $_SESSION['media_import'] ?? null;
            $id = (string) ($_POST['id'] ?? '');
            $item = null;
            foreach ($state['items'] ?? [] as $it) {
                if ($it['id'] === $id) { $item = $it; break; }
            }
            if (!$item) mi_json(['ok' => false, 'error' => 'Liste expirée : rechargez la page.'], 409);
            if (empty($_POST['rights'])) mi_json(['ok' => false, 'error' => 'Confirmez d\'abord que ces photos sont les vôtres.'], 422);

            @set_time_limit(120);
            $jpegs = mi_download_images($item);
            if (!$jpegs) mi_json(['ok' => false, 'error' => 'Photo impossible à télécharger (lien expiré ou refusé).'], 422);
            if (($_POST['dest'] ?? '') === 'media') {
                $count = mi_save_to_media($item, $jpegs);
            } else {
                $_SESSION['batch_import'] = mi_add_to_batch($_SESSION['batch_import'] ?? null, $item, $jpegs, __DIR__ . '/..');
                $count = count($jpegs);
            }
            $_SESSION['media_import']['done'][$id] = true;
            mi_json(['ok' => true, 'photos' => $count]);
        }

        case 'clear':
            unset($_SESSION['media_import']);
            break;

        default:
            flash_set('Action inconnue.', 'error');
    }
} catch (RuntimeException $e) {
    if ($action === 'import') mi_json(['ok' => false, 'error' => $e->getMessage()], 422);
    flash_set($e->getMessage(), 'error');
}

header('Location: ' . MI_PAGE);
exit;
