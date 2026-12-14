<?php

// Envoi de photos pour le MCP. Une image ne passe pas par les messages de l'assistant : l'outil product_photo_upload_url
// délivre un accès temporaire, limité à une fiche, puis les fichiers sont envoyés directement à /mcp-upload.php
// (multipart). Seule l'empreinte du jeton d'envoi est conservée ; les images sont ré-encodées avant d'être rangées.

const MCP_UPLOAD_TTL = 900;                 // 15 minutes
const MCP_UPLOAD_MAX_FILES = 20;            // photos par jeton
const MCP_UPLOAD_MAX_BYTES = 8 * 1024 * 1024;
const MCP_UPLOAD_MAX_PIXELS = 40_000_000;
const MCP_UPLOAD_PREFIX = 'bbmcpu_';

function mcp_upload_ensure_schema(): void
{
    db()->exec('CREATE TABLE IF NOT EXISTS mcp_uploads (hash TEXT PRIMARY KEY, ref TEXT NOT NULL, expires_at INTEGER NOT NULL, remaining INTEGER NOT NULL)');
}

/** Nouvel accès d'envoi pour une fiche (le jeton n'est retourné qu'ici). */
function mcp_upload_token_create(string $ref): string
{
    mcp_upload_ensure_schema();
    db()->prepare('DELETE FROM mcp_uploads WHERE expires_at < ? OR remaining < 1')->execute([time()]);
    $token = MCP_UPLOAD_PREFIX . bin2hex(random_bytes(24));
    db()->prepare('INSERT INTO mcp_uploads (hash, ref, expires_at, remaining) VALUES (?, ?, ?, ?)')
        ->execute([hash('sha256', $token), $ref, time() + MCP_UPLOAD_TTL, MCP_UPLOAD_MAX_FILES]);
    return $token;
}

/** Référence de la fiche visée, ou null si le jeton est faux, expiré ou épuisé. */
function mcp_upload_token_ref(string $token): ?string
{
    if (!preg_match('/^' . MCP_UPLOAD_PREFIX . '[a-f0-9]{48}$/', $token)) return null;
    mcp_upload_ensure_schema();
    $st = db()->prepare('SELECT ref FROM mcp_uploads WHERE hash = ? AND expires_at >= ? AND remaining > 0');
    $st->execute([hash('sha256', $token), time()]);
    $ref = $st->fetchColumn();
    return $ref === false ? null : (string) $ref;
}

function mcp_upload_token_use(string $token): void
{
    db()->prepare('UPDATE mcp_uploads SET remaining = remaining - 1 WHERE hash = ?')->execute([hash('sha256', $token)]);
}

/** Coupe les envois en attente (« Révoquer » / « Nouveau jeton »). */
function mcp_upload_revoke_all(): void
{
    mcp_upload_ensure_schema();
    db()->exec('DELETE FROM mcp_uploads');
}

/** Contrôle un fichier reçu avant tout décodage. */
function mcp_upload_check_image(string $file): void
{
    $size = is_file($file) ? (int) filesize($file) : 0;
    if ($size < 1 || $size > MCP_UPLOAD_MAX_BYTES) throw new McpToolError('Image absente ou de plus de 8 Mo.');
    $info = @getimagesize($file);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) throw new McpToolError('Format accepté : JPEG, PNG ou WebP.');
    if ($info[0] * $info[1] > MCP_UPLOAD_MAX_PIXELS) throw new McpToolError('Image trop grande (40 mégapixels au plus).');
}

/**
 * Range une image (et sa version smartphone éventuelle) sur la fiche.
 * $watermarked : l'image porte déjà la mention « IA », à ne pas ajouter une seconde fois.
 */
function mcp_upload_store(string $ref, string $file, ?string $mobileFile, string $label, bool $illustration, bool $hidden, bool $watermarked): array
{
    if (!get_product($ref)) throw new McpToolError('Produit introuvable.');
    mcp_upload_check_image($file);
    if ($mobileFile !== null) mcp_upload_check_image($mobileFile);

    $save = static function (string $src) use ($ref, $watermarked): string {
        $path = copy_photo_into_uploads($src, 'product-' . $ref, 1800, 90);
        if ($path === null) throw new McpToolError('Image illisible.');
        if (!$watermarked) return $path;
        $marked = preg_replace('/\.jpg$/', '-ia.jpg', $path);
        return rename(dirname(__DIR__) . '/' . $path, dirname(__DIR__) . '/' . $marked) ? $marked : $path;
    };
    mcp_backup_before_write();
    $path = $save($file);
    $mobile = $mobileFile !== null ? $save($mobileFile) : null;
    $id = add_product_photo($ref, $path, $label !== '' ? $label : 'Autre vue', $illustration, 'photo', $mobile);
    if ($hidden) {
        db()->prepare('UPDATE product_photos SET is_hidden = 1 WHERE id = ?')->execute([$id]);
        sync_cover_photo($ref);
    }
    $st = db()->prepare('SELECT id, path, path_mobile, label, is_illustration, is_hidden FROM product_photos WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC);
}
