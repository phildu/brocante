<?php
// Contenu de la fenêtre « extrait » d'une fiche (voir includes/extrait.php).
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/extrait.php';

header('Content-Type: application/json; charset=utf-8');
session_write_close();   // la recherche peut durer : ne pas bloquer les autres pages du visiteur

$product = get_product((string) ($_GET['ref'] ?? ''));
$data = $product ? extrait_lookup($product) : ['ok' => false];
if (!$data['ok']) http_response_code(404);
echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
