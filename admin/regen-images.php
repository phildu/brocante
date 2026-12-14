<?php
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/image-refresh.php';
require_admin();

$back = ($_POST['back'] ?? '') === '/admin/rapport-fiches.php' ? '/admin/rapport-fiches.php' : '/admin/catalog.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    shop_require_csrf();
    set_time_limit(300);
    $error = product_images_refresh((string) ($_POST['ref'] ?? ''));
    flash_set($error ?? 'Images régénérées.', $error ? 'error' : 'success');
}
header('Location: ' . $back);
exit;
