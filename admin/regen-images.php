<?php
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/image-refresh.php';
require_admin();

$back = ($_POST['back'] ?? '') === '/admin/rapport-fiches.php' ? '/admin/rapport-fiches.php' : '/admin/catalog.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    shop_require_csrf();
    set_time_limit(300);
    if (isset($_POST['watermark'])) {
        $count = 0;
        foreach (get_products(null, true) as $product) {
            $done = ai_watermark_refresh($product['ref']);
            if ($done) sync_cover_photo($product['ref']);
            $count += $done;
        }
        flash_set("Filigrane fondu appliqué à $count image(s).", 'success');
        header('Location: /admin/catalog.php');
        exit;
    }
    $error = product_images_refresh((string) ($_POST['ref'] ?? ''));
    flash_set($error ?? 'Images régénérées.', $error ? 'error' : 'success');
}
header('Location: ' . $back);
exit;
