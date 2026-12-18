<?php

// Annuaire des marchands d'une galerie (marché, puces…) : une page publique /galerie/<identifiant>/marchands/ avec recherche et filtres, pour des
// marchands qui n'ont pas de boutique sur la plateforme. Page publique : galerie/marchands.php ; administration : portail/galerie-marchands.php.
//
// Stockage : data/galeries/<identifiant>.marchands.json = {"published": bool, "merchants": [...]} ; captures d'écran sous uploads/galeries/.
// Jamais d'e-mail, de téléphone ni de nom de contact : ils sont retirés des descriptions et ne font pas partie des champs.
//
// Consentement : sans accord explicite du marchand, seules les informations de base sont publiées (nom, emplacement, catégories, jours).
// Sur le plan seulement, le logo et un lien (le site, à défaut Instagram) restent affichés sans accord (gmd_plan_fiche).
// La présentation, la capture et les liens (GMD_CONSENT_FIELDS) attendent l'accord donné à la validation de la création de son compte
// (inscription/creer.php), enregistré dans data/galeries/<identifiant>.consentements.json. Ce fichier contient des e-mails : il ne voyage pas.

require_once __DIR__ . '/galleries.php';

const GMD_MAX = 600;
const GMD_SHOT_MAX_BYTES = 3145728;   // 3 Mo par capture dans le fichier importé

/** Ce qui n'est publié qu'avec l'accord du marchand. */
const GMD_CONSENT_FIELDS = ['desc', 'shot', 'site', 'facebook', 'instagram'];
const GMD_CONSENT_TEXT = 'J’autorise l’organisateur à publier, dans son annuaire et sur son plan, ma présentation, l’image de mon site et mes liens (site, Instagram, Facebook). Facultatif : je peux retirer cet accord à tout moment auprès de lui.';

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

function gmd_logo(string $path): string
{
    return preg_match('#^uploads/galeries/[a-z0-9][a-z0-9._-]*\.png$#', $path) ? $path : '';
}

/** Lien externe publiable, sinon ''. */
function gmd_url($v): string
{
    $v = trim(is_scalar($v) ? (string) $v : '');
    return mb_strlen($v) <= 200 && preg_match('#^https?://[^\s<>"\'@]+$#i', $v) ? $v : '';
}

/** Vendeur dans la fenêtre du plan : sans accord, un seul lien (le site, à défaut Instagram) s'ajoute aux informations de base. */
function gmd_plan_fiche(array $fiche, bool $authorized): array
{
    if ($authorized) return $fiche;
    $out = gmd_publishable($fiche, false);
    foreach (['site', 'instagram'] as $key) {
        $url = gmd_url($fiche[$key] ?? '');
        if ($url !== '') { $out[$key] = $url; break; }
    }
    return $out;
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
    // Les adresses web écrites dans la description sont retirées : elles figurent dans les liens de la fiche.
    $desc = (string) preg_replace('#\b(?:https?://|www\.)\S+#iu', '', $line($raw['desc'] ?? '', 600));
    $out = ['name' => $name, 'desc' => mb_substr(gmd_scrub($line($desc, 600)), 0, 300)];
    foreach (GMD_FACETS as $key => $_) $out[$key] = $list($raw[$key] ?? []);
    $out['places'] = $list($raw['places'] ?? []);
    foreach (['site', 'facebook', 'instagram'] as $key) $out[$key] = gmd_url($raw[$key] ?? '');
    $out['shot'] = gmd_shot((string) ($raw['shot'] ?? ''));
    $out['logo'] = gmd_logo((string) ($raw['logo'] ?? ''));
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

/** Rang de la fiche d'un vendeur du plan : même nom, et cet emplacement ; sans emplacement concordant, seulement s'il n'y a pas d'homonyme. */
function gmd_find(array $merchants, string $name, string $place = ''): ?int
{
    $key = gallery_slugify($name);
    $same = [];
    foreach ($merchants as $i => $m) {
        if (gallery_slugify($m['name']) !== $key) continue;
        if ($place !== '' && in_array($place, $m['places'], true)) return $i;
        $same[] = $i;
    }
    return count($same) === 1 ? $same[0] : null;
}

/** Identifiant d'une fiche, stable d'un import à l'autre : sert à y rattacher un accord. */
function gmd_id(array $merchant): string
{
    return gallery_slugify($merchant['name']) . '@' . ($merchant['places'][0] ?? '');
}

/** La fiche telle qu'on peut la publier : sans accord, les champs soumis à consentement sont vidés. */
function gmd_publishable(array $merchant, bool $authorized): array
{
    if (!$authorized) {
        foreach (GMD_CONSENT_FIELDS as $key) {
            if (isset($merchant[$key])) $merchant[$key] = '';
        }
    }
    return $merchant;
}

function gmd_consent_file(string $slug): string
{
    return gallery_slug_valid($slug) ? galleries_dir() . '/' . $slug . '.consentements.json' : '';
}

/** @return array<string, array{email:string, shop:string, at:int, text:string}> accords par identifiant de fiche */
function gmd_consents(string $slug): array
{
    $file = gmd_consent_file($slug);
    $data = $file !== '' && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    return is_array($data) ? $data : [];
}

function gmd_consents_write(string $slug, array $consents): bool
{
    $file = gmd_consent_file($slug);
    return $file !== '' && @file_put_contents($file, json_encode($consents, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX) !== false;
}

/** Enregistre l'accord donné pour une fiche de l'annuaire (un accord déjà en place n'est pas remplacé). */
function gmd_consent_record(string $slug, string $id, string $email, string $shop): bool
{
    if (!in_array($id, array_map('gmd_id', gmd_load($slug)['merchants']), true)) return false;
    $consents = gmd_consents($slug);
    if (isset($consents[$id])) return false;
    $consents[$id] = ['email' => $email, 'shop' => $shop, 'at' => time(), 'text' => GMD_CONSENT_TEXT];
    return gmd_consents_write($slug, $consents);
}

function gmd_consent_revoke(string $slug, string $id): bool
{
    $consents = gmd_consents($slug);
    unset($consents[$id]);
    return gmd_consents_write($slug, $consents);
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

/** Réencode un logo en PNG (transparence gardée, 240 × 120 au plus) sous uploads/galeries/ ; '' si l'image ne convient pas. */
function gmd_store_logo(string $bytes, string $slug): string
{
    $info = $bytes !== '' && strlen($bytes) <= GMD_SHOT_MAX_BYTES ? @getimagesizefromstring($bytes) : false;
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] * $info[1] > 16000000) return '';
    $src = @imagecreatefromstring($bytes);
    if (!$src) return '';
    [$w, $h] = [imagesx($src), imagesy($src)];
    $scale = min(1, 240 / $w, 120 / $h);
    [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
    $dst = imagecreatetruecolor($nw, $nh);
    imagealphablending($dst, false);
    imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    $dir = dirname(__DIR__) . '/uploads/galeries';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return '';
    $name = $slug . '-marchand-logo-' . substr(sha1($bytes), 0, 16) . '.png';
    return imagepng($dst, "$dir/$name", 6) ? 'uploads/galeries/' . $name : '';
}

/**
 * Importe un paquet .zip : annuaire.json ({"merchants": [...]}) et captures/<fichier> cités par la clé « capture » d'une fiche ;
 * de même logos/<fichier> par la clé « logo ».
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
            $merchant['logo'] = '';
            $logo = is_array($row) ? (string) ($row['logo'] ?? '') : '';
            if (preg_match('#^logos/[A-Za-z0-9._-]+\.(?:jpe?g|png|webp)$#i', $logo)) {
                $entry = $zip->statName($logo);
                if ($entry && $entry['size'] <= GMD_SHOT_MAX_BYTES) $merchant['logo'] = gmd_store_logo((string) $zip->getFromName($logo), $slug);
            }
            $merchants[] = $merchant;
        }
    } finally {
        $zip->close();
    }
    if (!$merchants) throw new InvalidArgumentException('Aucune fiche avec un nom dans « annuaire.json ».');
    $old = gmd_load($slug);
    if (!gmd_save($slug, ['published' => $old['published'], 'merchants' => $merchants])) throw new RuntimeException('Enregistrement impossible.');
    $kept = array_merge(array_column($merchants, 'shot'), array_column($merchants, 'logo'));
    foreach (array_merge(array_column($old['merchants'], 'shot'), array_column($old['merchants'], 'logo')) as $previous) {
        if ($previous !== '' && !in_array($previous, $kept, true)) gallery_image_delete($previous);
    }
    return ['merchants' => count($merchants), 'shots' => $shots];
}

/** Supprime l'annuaire et ses captures. */
function gmd_delete_all(string $slug): void
{
    $file = gmd_file($slug);
    if ($file === '' || !is_file($file)) return;
    $merchants = gmd_load($slug)['merchants'];
    foreach (array_merge(array_column($merchants, 'shot'), array_column($merchants, 'logo')) as $image) {
        if ($image !== '') gallery_image_delete($image);
    }
    @unlink($file);
}

/** Galerie supprimée : l'annuaire, ses captures et les accords. */
function gmd_delete_gallery(string $slug): void
{
    gmd_delete_all($slug);
    $consents = gmd_consent_file($slug);
    if ($consents !== '' && is_file($consents)) @unlink($consents);
}
