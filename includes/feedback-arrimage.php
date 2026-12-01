<?php

// Remontée des retours testeurs vers le hub Arrimage (arrimage.com), qui centralise
// les retours de tous les projets. Contrat : kit Arrimage, POST /api/v1/feedback.
//
// Réglages (portail → Retours → « Remontée vers Arrimage ») dans data/saas/arrimage.json :
//   enabled, hub_url, api_key. Sans clé, rien n'est mis en file ni envoyé.
// File d'attente : data/saas/arrimage-queue/*.json. Chaque événement y est écrit, puis
// envoyé en fin de requête ; s'il échoue (hub injoignable), il repart au passage suivant.
// Un événement refusé définitivement (401, 422…) est renommé en *.failed avec la raison.
//
// Les notes internes ne sont jamais envoyées ; les réponses aux testeurs le sont.

require_once __DIR__ . '/feedback.php';

const FEEDBACK_ARRIMAGE_DEFAULT_URL = 'https://arrimage.com/api/v1/feedback';
const FEEDBACK_ARRIMAGE_MAX_ATTEMPTS = 20;

function feedback_arrimage_file(): string
{
    return feedback_data_dir() . '/arrimage.json';
}

function feedback_arrimage_queue_dir(): string
{
    return feedback_data_dir() . '/arrimage-queue';
}

function feedback_arrimage_settings(): array
{
    $raw = is_file(feedback_arrimage_file()) ? json_decode((string) file_get_contents(feedback_arrimage_file()), true) : null;
    $raw = is_array($raw) ? $raw : [];
    $url = trim((string) ($raw['hub_url'] ?? ''));
    return [
        'enabled' => (bool) ($raw['enabled'] ?? false),
        'hub_url' => preg_match('#^https?://[^\s/]+/#i', $url) ? $url : FEEDBACK_ARRIMAGE_DEFAULT_URL,
        'api_key' => trim((string) ($raw['api_key'] ?? '')),
    ];
}

/** $in : enabled (bool), hub_url, api_key (vide = garder la clé actuelle), forget_key (bool). */
function feedback_arrimage_settings_save(array $in): array
{
    $current = feedback_arrimage_settings();
    $url = trim((string) ($in['hub_url'] ?? ''));
    if ($url !== '' && !preg_match('#^https?://[^\s/]+/\S*$#i', $url)) {
        throw new InvalidArgumentException("Adresse du hub invalide (ex. https://arrimage.com/api/v1/feedback).");
    }
    $key = trim((string) ($in['api_key'] ?? ''));
    if ($key !== '' && !preg_match('/^[A-Za-z0-9_\-.]{16,200}$/', $key)) {
        throw new InvalidArgumentException('Clé Arrimage invalide.');
    }
    $settings = [
        'enabled' => (bool) ($in['enabled'] ?? false),
        'hub_url' => $url !== '' ? $url : FEEDBACK_ARRIMAGE_DEFAULT_URL,
        'api_key' => !empty($in['forget_key']) ? '' : ($key !== '' ? $key : $current['api_key']),
    ];
    if (!feedback_json_write(feedback_arrimage_file(), $settings)) {
        throw new RuntimeException("Enregistrement impossible (droits d'écriture sur data/saas).");
    }
    return feedback_arrimage_settings();
}

function feedback_arrimage_active(?array $settings = null): bool
{
    $settings ??= feedback_arrimage_settings();
    return $settings['enabled'] && $settings['api_key'] !== '';
}

/** Retour brocante → corps de l'API Arrimage. */
function feedback_arrimage_payload(array $f, string $event): array
{
    $f = feedback_record_normalize($f);
    $replies = [];
    foreach ($f['replies'] as $r) {
        $replies[] = ['at' => (string) ($r['at'] ?? ''), 'by' => (string) ($r['by'] ?? ''), 'text' => (string) ($r['text'] ?? '')];
    }
    $attachments = [];
    if ($event === 'created' && $f['attachment'] !== '') {
        $path = feedback_media_path($f['attachment']);
        if ($path !== '' && is_file($path) && filesize($path) <= FEEDBACK_MAX_ATTACHMENT) {
            $mime = (string) (mime_content_type($path) ?: 'application/octet-stream');
            $attachments[] = ['name' => basename($path), 'mime' => $mime, 'data_base64' => base64_encode((string) file_get_contents($path))];
        }
    }
    $context = array_filter([
        'boutique' => $f['shop'],
        'boutique_nom' => $f['shop_name'],
        'galerie' => $f['gallery'],
        'module' => $f['module'],
        'source' => $f['source'],
        'titre_page' => $f['page_title'],
        'navigateur' => (string) ($f['context']['ua'] ?? ''),
        'ecran' => (string) ($f['context']['viewport'] ?? ''),
        'version' => (string) ($f['context']['version'] ?? ''),
    ], static fn ($v): bool => $v !== '' && $v !== null);
    $at = $event === 'created' ? $f['at'] : ($f['updated_at'] !== '' ? $f['updated_at'] : gmdate('c'));
    return [
        'external_id' => $f['id'],
        'event' => $event,
        'at' => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime((string) $at) ?: time()),
        'type' => $f['type'],
        'severity' => $f['severity'],
        'status' => $f['status'],
        'priority' => $f['priority'],
        'message' => mb_substr($f['message'], 0, FEEDBACK_MAX_MESSAGE),
        'page' => (string) (($f['url'] ?? '') !== '' ? $f['url'] : $f['page']),
        'surface' => $f['surface'],
        'role' => '',
        'author' => ['name' => $f['account'], 'email' => $f['email']],
        'context' => $context,
        'replies' => $replies,
        'attachments' => $attachments,
    ];
}

/**
 * Met un événement en file et programme l'envoi en fin de requête (la page n'attend pas le hub).
 * Ne lève jamais d'exception : la remontée ne doit pas casser le module de retours.
 */
function feedback_arrimage_push(array $record, string $event): void
{
    try {
        if (!feedback_arrimage_active()) return;
        feedback_arrimage_enqueue(feedback_arrimage_payload($record, $event));
        if (PHP_SAPI === 'cli') {
            feedback_arrimage_flush();
            return;
        }
        static $scheduled = false;
        if ($scheduled) return;
        $scheduled = true;
        register_shutdown_function(static function (): void {
            if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
            try {
                feedback_arrimage_flush(10);
            } catch (Throwable $e) {
                error_log('feedback-arrimage: ' . $e->getMessage());
            }
        });
    } catch (Throwable $e) {
        error_log('feedback-arrimage: ' . $e->getMessage());
    }
}

function feedback_arrimage_enqueue(array $payload): string
{
    $dir = feedback_arrimage_queue_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
        throw new RuntimeException("File d'attente Arrimage impossible à créer.");
    }
    $name = sprintf('%.6f', microtime(true)) . '-' . preg_replace('/[^A-Za-z0-9-]/', '_', (string) $payload['external_id'])
        . '-' . $payload['event'] . '.json';
    $item = ['attempts' => 0, 'next_try' => 0, 'last_error' => '', 'payload' => $payload];
    if (!feedback_json_write($dir . '/' . $name, $item)) {
        throw new RuntimeException("Écriture impossible dans la file d'attente Arrimage.");
    }
    return $dir . '/' . $name;
}

/** Envoi HTTP. @return array{0:int,1:string} [code (0 = réseau), corps] */
function feedback_arrimage_post(array $payload, array $settings): array
{
    if (is_callable($GLOBALS['feedback_arrimage_transport'] ?? null)) {
        return ($GLOBALS['feedback_arrimage_transport'])($payload, $settings);
    }
    $ch = curl_init($settings['hub_url']);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json', 'Accept: application/json',
            'Authorization: Bearer ' . $settings['api_key'], 'User-Agent: bricbrok-feedback/1.0',
        ],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_FOLLOWLOCATION => false,
    ]);
    $response = curl_exec($ch);
    $status = $response === false ? 0 : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    return [$status, $response === false ? curl_error($ch) : (string) $response];
}

/**
 * Renvoie la file, les plus anciens d'abord (ordre important : un « updated » suit son « created »).
 * @return array{sent:int,failed:int,retry:int,later:int}
 */
function feedback_arrimage_flush(int $max = 50, bool $force = false): array
{
    $counts = ['sent' => 0, 'failed' => 0, 'retry' => 0, 'later' => 0];
    $settings = feedback_arrimage_settings();
    if (!feedback_arrimage_active($settings)) return $counts;
    $files = glob(feedback_arrimage_queue_dir() . '/*.json') ?: [];
    sort($files);
    foreach (array_slice($files, 0, $max) as $path) {
        $result = feedback_arrimage_try($path, $settings, $force);
        $counts[$result]++;
        // Hub injoignable : inutile d'insister pendant cette requête, et l'ordre est préservé.
        if ($result === 'retry' || $result === 'later') break;
    }
    return $counts;
}

function feedback_arrimage_try(string $path, array $settings, bool $force): string
{
    $handle = @fopen($path, 'r+');
    if (!$handle) return 'later';
    if (!flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);
        return 'later';
    }
    try {
        $item = json_decode((string) stream_get_contents($handle), true);
        if (!is_array($item) || !is_array($item['payload'] ?? null)) {
            @rename($path, $path . '.failed');
            return 'failed';
        }
        if (!$force && (int) ($item['next_try'] ?? 0) > time()) return 'later';
        [$status, $body] = feedback_arrimage_post($item['payload'], $settings);
        if ($status >= 200 && $status < 300) {
            @unlink($path);
            return 'sent';
        }
        $item['attempts'] = (int) ($item['attempts'] ?? 0) + 1;
        $item['last_error'] = ($status ?: 'réseau') . ' ' . mb_substr($body, 0, 300);
        $definitive = in_array($status, [400, 401, 403, 404, 413, 422], true) || $item['attempts'] >= FEEDBACK_ARRIMAGE_MAX_ATTEMPTS;
        ftruncate($handle, 0);
        rewind($handle);
        if ($definitive) {
            fwrite($handle, json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            @rename($path, $path . '.failed');
            error_log('feedback-arrimage: envoi refusé ' . basename($path) . ' ' . $item['last_error']);
            return 'failed';
        }
        $item['next_try'] = time() + min(3600, 60 * (2 ** min(6, $item['attempts'] - 1)));
        fwrite($handle, json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return 'retry';
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/** @return array{queued:int,failed:int,last_error:string} */
function feedback_arrimage_status(): array
{
    $queued = glob(feedback_arrimage_queue_dir() . '/*.json') ?: [];
    $failed = glob(feedback_arrimage_queue_dir() . '/*.json.failed') ?: [];
    $last = '';
    $files = array_merge($queued, $failed);
    rsort($files);
    foreach ($files as $file) {
        $item = json_decode((string) @file_get_contents($file), true);
        if (is_array($item) && ($item['last_error'] ?? '') !== '') {
            $last = (string) $item['last_error'];
            break;
        }
    }
    return ['queued' => count($queued), 'failed' => count($failed), 'last_error' => $last];
}

/** Remet en file les envois refusés (après correction de la clé, par exemple). */
function feedback_arrimage_retry_failed(): int
{
    $n = 0;
    foreach (glob(feedback_arrimage_queue_dir() . '/*.json.failed') ?: [] as $file) {
        $item = json_decode((string) file_get_contents($file), true);
        if (!is_array($item)) continue;
        $item['attempts'] = 0;
        $item['next_try'] = 0;
        if (feedback_json_write(substr($file, 0, -7), $item)) {
            @unlink($file);
            $n++;
        }
    }
    return $n;
}

/** Met en file tous les retours existants (première connexion au hub). Renvoie leur nombre. */
function feedback_arrimage_backfill(): int
{
    if (!feedback_arrimage_active()) return 0;
    $n = 0;
    foreach (array_reverse(feedback_all()) as $f) {
        feedback_arrimage_enqueue(feedback_arrimage_payload($f, 'created'));
        if ($f['updated_at'] !== '' && $f['updated_at'] !== $f['at']) {
            feedback_arrimage_enqueue(feedback_arrimage_payload($f, 'updated'));
        }
        $n++;
    }
    return $n;
}
