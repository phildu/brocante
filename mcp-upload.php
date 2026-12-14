<?php
// Envoi d'une photo de fiche (multipart/form-data : photo, mobile, label, illustration, hidden, watermarked).
// Accès : en-tête « X-Upload-Token » obtenu par l'outil MCP product_photo_upload_url. Détails : MCP.md.
require_once __DIR__ . '/includes/mcp.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Type: application/json; charset=utf-8');

function mcp_upload_reply(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

set_exception_handler(static function (Throwable $e): void {
    error_log('MCP envoi : ' . $e->getMessage() . ' (' . $e->getFile() . ':' . $e->getLine() . ')');
    mcp_upload_reply(500, ['error' => 'Erreur interne : vérifiez avec product_get avant de renvoyer.']);
});

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') mcp_upload_reply(405, ['error' => 'Utilisez POST (multipart).']);
$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
if (!$https && app_env() !== 'local') mcp_upload_reply(400, ['error' => 'HTTPS obligatoire.']);
if (($_SERVER['HTTP_ORIGIN'] ?? '') !== '') mcp_upload_reply(403, ['error' => 'Origine refusée.']);

$ip = mcp_client_ip();
$token = (string) ($_SERVER['HTTP_X_UPLOAD_TOKEN'] ?? '');
$ref = mcp_upload_token_ref($token);
if ($ref === null) {
    if (mcp_auth_blocked($ip)) mcp_upload_reply(429, ['error' => 'Trop d\'échecs : réessayez dans quelques minutes.']);
    mcp_audit('auth', null, 'refus');
    usleep(400000);
    mcp_upload_reply(401, ['error' => 'Accès d\'envoi invalide ou expiré : redemandez une adresse avec product_photo_upload_url.']);
}

$received = static function (string $field): ?string {
    $f = $_FILES[$field] ?? null;
    if ($f === null) return null;
    if (($f['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) throw new McpToolError("Envoi du fichier « $field » échoué (trop lourd ?).");
    return (string) $f['tmp_name'];
};
$args = ['ref' => $ref];
try {
    $photo = $received('photo') ?? throw new McpToolError('Champ « photo » manquant.');
    $label = mcp_str($_POST['label'] ?? '', 80);
    $flag = static fn (string $k): bool => (bool) mcp_bool($_POST[$k] ?? '0');
    $args += ['label' => $label];
    $row = mcp_upload_store($ref, $photo, $received('mobile'), $label, $flag('illustration'), $flag('hidden'), $flag('watermarked'));
    mcp_upload_token_use($token);
    mcp_audit('product_photo_upload', $args, 'ok', null, $row);
    mcp_upload_reply(200, ['photo' => $row]);
} catch (McpToolError $e) {
    mcp_audit('product_photo_upload', $args, 'refus : ' . $e->getMessage());
    mcp_upload_reply(422, ['error' => $e->getMessage()]);
}
