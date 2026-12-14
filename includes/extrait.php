<?php

// Extrait d'un livre, d'un disque / CD ou d'un DVD, proposé sur la fiche publique.
//
// Priorité au lien saisi par le vendeur (products.extrait_url). Sinon, recherche automatique sans clé d'API :
//   lire    : aperçu Google Books ou Open Library, d'après l'ISBN ;
//   écouter : extraits de 30 secondes du catalogue Apple Music (iTunes Search), d'après « Artiste — Titre » ;
//   voir    : recherche de la bande-annonce sur YouTube.
//
// Pour un livre, le texte recopié par le vendeur (products.extrait_texte) passe avant tout : aucune recherche, aucune IA.

require_once __DIR__ . '/barcode.php';

/** 'lire', 'ecouter', 'voir' ou null si la pièce n'a pas d'extrait possible. */
function extrait_kind(array $p): ?string
{
    if (($p['nature'] ?? '') !== 'livres_medias') return null;
    $sous = (string) ($p['sous_categorie'] ?? '');
    if (in_array($sous, ['livres', 'bd', 'livres_enfants', 'livres_cuisine'], true)) return 'lire';
    if (!in_array($sous, ['vinyles', 'cassettes'], true)) return null;
    // « Cassettes, CD et DVD » : le support est dans les matières (fiche scannée) ou dans le nom.
    $support = ($p['materials'] ?? '') . ' ' . ($p['name'] ?? '');
    return preg_match('/\b(dvd|blu-?ray|vhs)\b|video/iu', $support) ? 'voir' : 'ecouter';
}

function extrait_label(string $kind): string
{
    return ['lire' => 'Lire un extrait', 'ecouter' => 'Écouter un extrait', 'voir' => 'Voir un extrait'][$kind];
}

function extrait_isbn(array $p): string
{
    $code = (string) ($p['barcode'] ?? '');
    if (barcode_isbn10_valid($code)) return barcode_isbn10_to_13($code);
    return preg_match('/^97[89]\d{10}$/', $code) ? $code : '';
}

/** Citation courte : lignes nettoyées, 1500 caractères au plus. */
function extrait_texte_clean($value): string
{
    $v = trim(preg_replace("/\n{3,}/", "\n\n", str_replace("\r", '', (string) $value)));
    return mb_substr($v, 0, 1500);
}

/** Ce que la fenêtre doit afficher pour le lien du vendeur : ['type' => 'frame' | 'audio' | 'video' | 'link', 'url' => ...]. */
function extrait_embed(string $url): array
{
    $host = preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    $path = (string) parse_url($url, PHP_URL_PATH);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $frame = static fn (string $src): array => ['type' => 'frame', 'url' => $src];
    if ($host === 'youtu.be' && preg_match('#^/([\w-]{11})#', $path, $m)) return $frame('https://www.youtube-nocookie.com/embed/' . $m[1]);
    if (in_array($host, ['youtube.com', 'm.youtube.com', 'music.youtube.com'], true)) {
        $id = is_string($query['v'] ?? null) ? $query['v'] : (preg_match('#^/(?:shorts|embed)/([\w-]{11})#', $path, $m) ? $m[1] : '');
        if (preg_match('/^[\w-]{11}$/', $id)) return $frame('https://www.youtube-nocookie.com/embed/' . $id);
    }
    if ($host === 'vimeo.com' && preg_match('#^/(\d+)#', $path, $m)) return $frame('https://player.vimeo.com/video/' . $m[1]);
    if ($host === 'dailymotion.com' && preg_match('#^/video/([a-z0-9]+)#i', $path, $m)) return $frame('https://www.dailymotion.com/embed/video/' . $m[1]);
    if ($host === 'deezer.com' && preg_match('#/(track|album|playlist)/(\d+)#', $path, $m)) return $frame('https://widget.deezer.com/widget/auto/' . $m[1] . '/' . $m[2]);
    if ($host === 'open.spotify.com' && preg_match('#/(track|album|playlist|episode)/([A-Za-z0-9]+)#', $path, $m)) return $frame('https://open.spotify.com/embed/' . $m[1] . '/' . $m[2]);
    if (preg_match('/\.(mp3|m4a|ogg|wav)$/i', $path)) return ['type' => 'audio', 'url' => $url];
    if (preg_match('/\.(mp4|webm|m4v)$/i', $path)) return ['type' => 'video', 'url' => $url];
    return ['type' => 'link', 'url' => $url];
}

/** Le bouton (la fenêtre est construite par assets/extrait.js), ou '' s'il n'y a rien à proposer. */
function extrait_button_html(array $p): string
{
    $kind = extrait_kind($p);
    $custom = trim((string) ($p['extrait_url'] ?? ''));
    $text = trim((string) ($p['extrait_texte'] ?? ''));
    if ($kind === null || ($kind === 'lire' && $custom === '' && $text === '' && extrait_isbn($p) === '')) return '';
    $js = '/assets/extrait.js?v=' . (int) @filemtime(dirname(__DIR__) . '/assets/extrait.js');
    return '<button type="button" class="btn btn-ghost" data-extrait="' . h($p['ref']) . '">' . h(extrait_label($kind)) . '</button> '
        . '<script src="' . h($js) . '" defer></script>';
}

/** Comparaison souple d'un titre ou d'un artiste : sans accents, ponctuation ni mentions entre parenthèses. */
function extrait_norm(string $s): string
{
    $s = preg_replace('/\([^)]*\)|\[[^\]]*\]/u', ' ', mb_strtolower($s));
    $s = strtr($s, ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'œ' => 'oe']);
    return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s));
}

/** L'album trouvé est-il bien celui de la fiche ? Titre (et artiste s'il est connu) présents dans les deux sens. */
function extrait_album_matches(string $name, array $album): bool
{
    $parts = preg_split('/\s+[—–-]\s+/u', $name, 2);
    $wanted = ' ' . extrait_norm($name) . ' ';
    $title = extrait_norm((string) ($album['collectionName'] ?? ''));
    $title = trim(preg_replace('/ (single|ep)$/', '', $title));
    if ($title === '' || !str_contains($wanted, ' ' . $title . ' ')) return false;
    if (count($parts) < 2) return true;
    $artist = extrait_norm((string) ($album['artistName'] ?? ''));
    return $artist !== '' && str_contains($wanted, ' ' . $artist . ' ');
}

/** Pistes écoutables : ['tracks' => [['title', 'url']], 'page' => adresse de l'album]. */
function extrait_music(string $name): array
{
    $base = 'https://itunes.apple.com/';
    $term = trim(preg_replace('/\s+[—–-]\s+|\([^)]*\)|\b(cd|vinyle|cassette|33 ?t|45 ?t|lp)\b/iu', ' ', $name));
    $search = barcode_json($base . 'search?country=fr&media=music&entity=album&limit=10&term=' . rawurlencode($term));
    foreach ((array) ($search['results'] ?? []) as $album) {
        if (!extrait_album_matches($name, $album)) continue;
        $songs = barcode_json($base . 'lookup?country=fr&entity=song&id=' . (int) $album['collectionId']);
        $tracks = [];
        foreach ((array) ($songs['results'] ?? []) as $s) {
            if (($s['wrapperType'] ?? '') === 'track' && str_starts_with((string) ($s['previewUrl'] ?? ''), 'https://')) {
                $tracks[] = ['title' => (string) $s['trackName'], 'url' => (string) $s['previewUrl']];
            }
        }
        if ($tracks) return ['tracks' => array_slice($tracks, 0, 30), 'page' => (string) ($album['collectionViewUrl'] ?? '')];
    }
    return ['tracks' => [], 'page' => ''];
}

/** Open Library donne-t-il vraiment à lire ? « restricted » (réservé, notamment aux lecteurs empêchés) et « noview » ne comptent pas. */
function extrait_ol_readable(array $d): bool
{
    return in_array($d['preview'] ?? '', ['full', 'borrow'], true) && !empty($d['preview_url']);
}

/** Adresse d'un aperçu feuilletable pour cet ISBN, ou ''. */
function extrait_book(string $isbn): array
{
    $g = barcode_json('https://www.googleapis.com/books/v1/volumes?maxResults=1&q=isbn:' . $isbn);
    $item = $g['items'][0] ?? null;
    if ($item && in_array($item['accessInfo']['viewability'] ?? '', ['PARTIAL', 'ALL_PAGES'], true) && !empty($item['volumeInfo']['previewLink'])) {
        return ['url' => str_replace('http://', 'https://', (string) $item['volumeInfo']['previewLink']), 'source' => 'Google Books'];
    }
    $o = barcode_json('https://openlibrary.org/api/books?format=json&jscmd=viewapi&bibkeys=ISBN:' . $isbn);
    $d = $o['ISBN:' . $isbn] ?? null;
    if ($d && extrait_ol_readable($d)) {
        return ['url' => (string) $d['preview_url'], 'source' => 'Open Library'];
    }
    return ['url' => '', 'source' => ''];
}

/** Contenu de la fenêtre d'extrait. Résultats gardés 30 jours (1 jour quand rien n'est trouvé). */
function extrait_lookup(array $p): array
{
    $kind = extrait_kind($p);
    if ($kind === null) return ['ok' => false];
    $out = ['ok' => true, 'title' => extrait_label($kind) . ' — ' . $p['name']];
    $custom = trim((string) ($p['extrait_url'] ?? ''));
    $hasLink = (bool) preg_match('#^https?://#i', $custom);
    $text = $kind === 'lire' ? extrait_texte_clean($p['extrait_texte'] ?? '') : '';
    if ($text !== '') return $out + ['type' => 'text', 'text' => $text] + ($hasLink ? ['url' => $custom] : []);
    if ($hasLink) return $out + extrait_embed($custom);

    if ($kind === 'voir') {
        return $out + ['type' => 'link', 'url' => 'https://www.youtube.com/results?search_query=' . rawurlencode($p['name'] . ' bande annonce'), 'text' => 'Chercher la bande-annonce sur YouTube'];
    }
    $key = $kind === 'lire' ? extrait_isbn($p) : (string) $p['name'];
    if ($key === '') return ['ok' => false];
    $cache = dirname(__DIR__) . '/data/extraits/' . sha1('v2|' . $kind . '|' . $key) . '.json';
    $found = is_file($cache) ? json_decode((string) file_get_contents($cache), true) : null;
    if (!is_array($found) || time() - filemtime($cache) > (empty($found['tracks']) && empty($found['url']) ? 1 : 30) * 86400) {
        $found = $kind === 'lire' ? extrait_book($key) : extrait_music($key);
        if (is_dir(dirname($cache)) || @mkdir(dirname($cache), 0755, true)) @file_put_contents($cache, json_encode($found, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    if ($kind === 'ecouter') {
        if (!empty($found['tracks'])) return $out + ['type' => 'tracks', 'tracks' => $found['tracks'], 'url' => $found['page'], 'text' => 'Extraits fournis par Apple Music'];
        return $out + ['type' => 'link', 'url' => 'https://www.youtube.com/results?search_query=' . rawurlencode($p['name']), 'text' => 'Écouter sur YouTube'];
    }
    if (!empty($found['url'])) return $out + ['type' => 'link', 'url' => $found['url'], 'text' => 'Feuilleter sur ' . $found['source']];
    return $out + ['type' => 'link', 'url' => 'https://books.google.fr/books?vid=ISBN' . $key, 'text' => 'Pas d’aperçu trouvé : voir la fiche sur Google Livres'];
}
