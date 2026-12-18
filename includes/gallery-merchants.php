<?php

// Annuaire des marchands d'une galerie (marché, puces…) : une page publique /galerie/<identifiant>/marchands/ avec recherche et filtres, pour des
// marchands qui n'ont pas de boutique sur la plateforme. Page publique : galerie/marchands.php ; administration : portail/galerie-marchands.php.
//
// Stockage : data/galeries/<identifiant>.marchands.json = {"published": bool, "merchants": [...]} ; captures d'écran sous uploads/galeries/.
// Jamais d'e-mail, de téléphone ni de nom de contact : ils sont retirés des descriptions et ne font pas partie des champs.

require_once __DIR__ . '/galleries.php';

const GMD_MAX = 600;
const GMD_SHOT_MAX_BYTES = 3145728;   // 3 Mo par capture dans le fichier importé

/** Critères de tri (listes de valeurs) : clé => titre du filtre. */
const GMD_FACETS = [
    'quarter' => 'Quartier',
    'types' => 'Type de boutique',
    'goods' => 'Marchandises',
    'days' => "Jours d'ouverture",
    'eras' => 'Époques',
    'materials' => 'Matières',
    'origins' => 'Provenance',
];

function gmd_file(string $slug): string
{
    return gallery_slug_valid($slug) ? galleries_dir() . '/' . $slug . '.marchands.json' : '';
}

/** Retire e-mails et numéros de téléphone d'un texte libre. */
function gmd_scrub(string $text): string
{
    $text = (string) preg_replace('/[^\s<>()]+@[^\s<>()]+\.[a-z]{2,}/iu', '', $text);
    $text = (string) preg_replace('/(?:\+|\b0)[\d .()\/-]{7,}\d/', '', $text);
    return trim((string) preg_replace('/[ \t]{2,}/', ' ', $text), " \t\n\r-–—|:,");
}

function gmd_shot(string $path): string
{
    return preg_match('#^uploads/galeries/[a-z0-9][a-z0-9._-]*\.jpg$#', $path) ? $path : '';
}

/** Une fiche nettoyée, ou null sans nom. */
function gmd_normalize($raw): ?array
{
    if (!is_array($raw)) return null;
    $line = static fn ($v, int $max): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', is_scalar($v) ? (string) $v : '')), 0, $max);
    $name = gmd_scrub($line($raw['name'] ?? '', 80));
    if ($name === '') return null;
    $list = static function ($v) use ($line): array {
        $out = [];
        foreach ((array) $v as $item) {
            $item = $line($item, 60);
            if ($item !== '' && !in_array($item, $out, true)) $out[] = $item;
        }
        return array_slice($out, 0, 30);
    };
    $url = static function ($v): string {
        $v = trim(is_scalar($v) ? (string) $v : '');
        return mb_strlen($v) <= 200 && preg_match('#^https?://[^\s<>"\'@]+$#i', $v) ? $v : '';
    };
    // Les adresses web écrites dans la description sont retirées : elles figurent dans les liens de la fiche.
    $desc = (string) preg_replace('#\b(?:https?://|www\.)\S+#iu', '', $line($raw['desc'] ?? '', 600));
    $out = ['name' => $name, 'desc' => mb_substr(gmd_scrub($line($desc, 600)), 0, 300)];
    foreach (GMD_FACETS as $key => $_) $out[$key] = $list($raw[$key] ?? []);
    $out['places'] = $list($raw['places'] ?? []);
    foreach (['site', 'facebook', 'instagram'] as $key) $out[$key] = $url($raw[$key] ?? '');
    $out['shot'] = gmd_shot((string) ($raw['shot'] ?? ''));
    return $out;
}

/** @return array{published:bool, merchants:list<array>} */
function gmd_load(string $slug): array
{
    $file = gmd_file($slug);
    $data = $file !== '' && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    $merchants = array_values(array_filter(array_map('gmd_normalize', array_slice((array) ($data['merchants'] ?? []), 0, GMD_MAX))));
    return ['published' => !empty($data['published']), 'merchants' => $merchants];
}

function gmd_save(string $slug, array $data): bool
{
    $file = gmd_file($slug);
    if ($file === '') return false;
    if (!is_dir(dirname($file)) && !@mkdir(dirname($file), 0755, true)) return false;
    $clean = ['published' => !empty($data['published']),
        'merchants' => array_values(array_filter(array_map('gmd_normalize', array_slice((array) ($data['merchants'] ?? []), 0, GMD_MAX))))];
    return @file_put_contents($file, json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX) !== false;
}

/** Ancre de chaque fiche dans la page de l'annuaire, dans l'ordre enregistré (deux homonymes restent distincts). @return list<string> */
function gmd_anchors(array $merchants): array
{
    $seen = $out = [];
    foreach ($merchants as $m) {
        $base = 'm-' . gallery_slugify($m['name']);
        $seen[$base] = ($seen[$base] ?? 0) + 1;
        $out[] = $seen[$base] > 1 ? $base . '-' . $seen[$base] : $base;
    }
    return $out;
}

/** Ancre de la fiche d'un vendeur du plan (même nom ; entre homonymes, celui de cet emplacement), '' s'il n'est pas dans l'annuaire. */
function gmd_anchor_for(array $merchants, array $anchors, string $name, string $place = ''): string
{
    $key = gallery_slugify($name);
    $found = '';
    foreach ($merchants as $i => $m) {
        if (gallery_slugify($m['name']) !== $key) continue;
        if ($place !== '' && in_array($place, $m['places'], true)) return $anchors[$i];
        if ($found === '') $found = $anchors[$i];
    }
    return $found;
}

/** La galerie a-t-elle un annuaire affiché au public ? */
function gmd_public(string $slug): bool
{
    $file = gmd_file($slug);
    if ($file === '' || !is_file($file)) return false;
    $data = gmd_load($slug);
    return $data['published'] && $data['merchants'];
}

/** Réencode une capture en JPEG (largeur 640 au plus) sous uploads/galeries/ ; '' si l'image ne convient pas. */
function gmd_store_shot(string $bytes, string $slug): string
{
    $info = $bytes !== '' && strlen($bytes) <= GMD_SHOT_MAX_BYTES ? @getimagesizefromstring($bytes) : false;
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] * $info[1] > 16000000) return '';
    $src = @imagecreatefromstring($bytes);
    if (!$src) return '';
    [$w, $h] = [imagesx($src), imagesy($src)];
    $scale = min(1, 640 / $w);
    [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
    $dst = imagecreatetruecolor($nw, $nh);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    $dir = dirname(__DIR__) . '/uploads/galeries';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return '';
    // Nom tiré du contenu : réimporter le même fichier ne multiplie pas les images.
    $name = $slug . '-marchand-' . substr(sha1($bytes), 0, 16) . '.jpg';
    return imagejpeg($dst, "$dir/$name", 80) ? 'uploads/galeries/' . $name : '';
}

/**
 * Importe un paquet .zip : annuaire.json ({"merchants": [...]}) et captures/<fichier> cités par la clé « capture » d'une fiche.
 * Remplace la liste ; l'état publié est conservé. @return array{merchants:int, shots:int}
 */
function gmd_import_zip(string $slug, string $path): array
{
    if (gmd_file($slug) === '') throw new InvalidArgumentException('Galerie inconnue.');
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new InvalidArgumentException('Fichier illisible : envoyez un .zip.');
    try {
        $stat = $zip->statName('annuaire.json');
        if (!$stat || $stat['size'] > 2097152) throw new InvalidArgumentException('Le .zip doit contenir « annuaire.json » (2 Mo au plus).');
        $json = json_decode((string) $zip->getFromName('annuaire.json'), true);
        $rows = is_array($json) ? (array) ($json['merchants'] ?? $json) : [];
        $merchants = [];
        $shots = 0;
        foreach (array_slice(array_values($rows), 0, GMD_MAX) as $row) {
            $merchant = gmd_normalize($row);
            if (!$merchant) continue;
            $merchant['shot'] = '';
            $capture = is_array($row) ? (string) ($row['capture'] ?? '') : '';
            if (preg_match('#^captures/[A-Za-z0-9._-]+\.(?:jpe?g|png|webp)$#i', $capture)) {
                $entry = $zip->statName($capture);
                if ($entry && $entry['size'] <= GMD_SHOT_MAX_BYTES) $merchant['shot'] = gmd_store_shot((string) $zip->getFromName($capture), $slug);
                if ($merchant['shot'] !== '') $shots++;
            }
            $merchants[] = $merchant;
        }
    } finally {
        $zip->close();
    }
    if (!$merchants) throw new InvalidArgumentException('Aucune fiche avec un nom dans « annuaire.json ».');
    $old = gmd_load($slug);
    if (!gmd_save($slug, ['published' => $old['published'], 'merchants' => $merchants])) throw new RuntimeException('Enregistrement impossible.');
    $kept = array_column($merchants, 'shot');
    foreach (array_column($old['merchants'], 'shot') as $previous) {
        if ($previous !== '' && !in_array($previous, $kept, true)) gallery_image_delete($previous);
    }
    return ['merchants' => count($merchants), 'shots' => $shots];
}

/** Supprime l'annuaire et ses captures. */
function gmd_delete_all(string $slug): void
{
    $file = gmd_file($slug);
    if ($file === '' || !is_file($file)) return;
    foreach (array_column(gmd_load($slug)['merchants'], 'shot') as $shot) {
        if ($shot !== '') gallery_image_delete($shot);
    }
    @unlink($file);
}
