<?php
// Déplace un article vers une autre boutique de la famille (includes/shop-family.php). Réservé au compte principal.
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/shop-family.php';
require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /admin/catalog.php');
    exit;
}
admin_csrf_check();

try {
    if ((admin_session()['id'] ?? null) !== null) throw new InvalidArgumentException('Seul le compte principal peut déplacer un article.');
    $ref = (string) ($_POST['ref'] ?? '');
    [$shop, $cat] = array_pad(explode('|', (string) ($_POST['target'] ?? ''), 2), 2, '');
    $target = family_move_targets(tenant_slug())[$shop] ?? null;
    if ($target === null) throw new InvalidArgumentException('Choisissez la boutique et le rayon d’arrivée.');
    $category = array_column(family_categories($target), null, 'key')[$cat] ?? null;
    if ($category === null) throw new InvalidArgumentException('Rayon introuvable dans la boutique d’arrivée.');
    $to = ua_shop_db($target);
    if ($to === null) {
        require_once __DIR__ . '/../includes/seed.php';
        seed_tenant($target);
        $to = ua_shop_db($target) ?? throw new RuntimeException('Base de la boutique d’arrivée absente.');
    }
    $to->exec('PRAGMA foreign_keys = ON');
    family_move_product_rows(db(), $to, $ref, $category, (int) ($target['item_limit'] ?? 0));
    flash_set('Article déplacé dans « ' . $target['name'] . ' », rayon ' . $category['label'] . '.');
} catch (InvalidArgumentException $e) {
    flash_set($e->getMessage(), 'error');
} catch (Throwable $e) {
    error_log('Déplacement d’article : ' . $e->getMessage());
    flash_set("L'article n'a pas pu être déplacé.", 'error');
}
header('Location: /admin/catalog.php');
exit;
