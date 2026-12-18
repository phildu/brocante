<?php

// « Importer mes photos » : reprendre les photos déjà publiées par le commerçant sur sa page Facebook, son compte
// Instagram professionnel ou son site (page admin/media-import.php).
//
// Une « publication » a toujours la même forme, quelle que soit sa source :
//   ['id', 'source' => instagram|facebook|site, 'caption', 'date' (horodatage), 'link', 'images' => [URL…]]
//
// Meta : mêmes clés d'application que la connexion Facebook (includes/oauth.php) et même adresse de retour. Aucun jeton
// n'est conservé : la liste est lue au retour de Facebook puis le jeton est oublié.

require_once __DIR__ . '/oauth.php';
require_once __DIR__ . '/site-analyzer.php';     // site_analyzer_fetch() : lecture sûre d'une adresse publique
// connectors.php (téléchargement des photos) n'est chargé qu'au moment d'importer : il déclare des fonctions de même nom
// que shop-connectors.php, et les deux ne peuvent pas être chargés par la même page.

const MI_GRAPH_VERSION = 'v25.0';
const MI_META_SCOPE = 'pages_show_list,pages_read_engagement,instagram_basic';
const MI_MAX_POSTS = 120;              // par page Facebook ou compte Instagram
const MI_MAX_IMAGES_PER_POST = 10;     // un carrousel Instagram en compte 10 au plus
const MI_MAX_SITE_ITEMS = 200;

const MI_SOURCES = ['instagram' => 'Instagram', 'facebook' => 'Facebook', 'site' => 'Site web'];

// ── Publications ────────────────────────────────────────────────────────────

/** Publication normalisée, ou null sans image utilisable. Les images en http sont demandées en https. */
function mi_item(string $source, string $key, array $images, string $caption = '', int $date = 0, string $link = ''): ?array
{
    $urls = [];
    foreach ($images as $u) {
        $u = trim((string) $u);
        if (str_starts_with($u, '//')) $u = 'https:' . $u;
        $u = preg_replace('#^http://#i', 'https://', $u);
        if (preg_match('#^https://[^\s"<>]+$#i', $u)) $urls[$u] = true;
    }
    if (!$urls) return null;
    $urls = array_slice(array_keys($urls), 0, MI_MAX_IMAGES_PER_POST);
    return [
        'id' => substr(sha1($source . '|' . ($key !== '' ? $key : $urls[0])), 0, 16),
        'source' => $source,
        'caption' => mb_substr(trim($caption), 0, 1000),
        'date' => max(0, $date),
        'link' => preg_match('#^https?://#i', $link) ? $link : '',
        'images' => $urls,
    ];
}

/** Sans doublon, les plus récentes d'abord (les publications sans date gardent leur ordre). */
function mi_sort_items(array $items): array
{
    $unique = [];
    foreach (array_filter($items) as $it) $unique[$it['id']] ??= $it;
    $items = array_values($unique);
    usort($items, static fn (array $a, array $b): int => $b['date'] <=> $a['date']);
    return $items;
}

// ── Facebook et Instagram ───────────────────────────────────────────────────

/** Clés de l'application Meta (celles de la boutique, sinon celles de la plateforme), ou null si rien n'est configuré. */
function mi_meta_creds(): ?array
{
    return oauth_own_creds('facebook') ?? oauth_platform_creds('facebook');
}

function mi_meta_authorize_url(array $creds, string $state): string
{
    $dev = rtrim((string) (oauth_config()['dev_base'] ?? ''), '/');
    $base = $dev !== '' ? "$dev/facebook/authorize" : 'https://www.facebook.com/' . MI_GRAPH_VERSION . '/dialog/oauth';
    return $base . '?' . http_build_query([
        'client_id' => $creds['fields']['client_id'],
        'redirect_uri' => $creds['redirect'],
        'response_type' => 'code',
        'scope' => MI_META_SCOPE,
        'state' => $state,
    ], '', '&', PHP_QUERY_RFC3986);
}

function mi_graph_base(): string
{
    $dev = rtrim((string) (oauth_config()['dev_base'] ?? ''), '/');
    return $dev !== '' ? "$dev/graph" : 'https://graph.facebook.com/' . MI_GRAPH_VERSION;
}

/** Échange le code d'autorisation contre un jeton d'accès (utilisé aussitôt, jamais enregistré). */
function mi_meta_token(string $code, array $creds): string
{
    $res = oauth_http('POST', mi_graph_base() . '/oauth/access_token', [
        'client_id' => $creds['fields']['client_id'],
        'client_secret' => $creds['fields']['client_secret'],
        'redirect_uri' => $creds['redirect'],
        'code' => $code,
    ]);
    $token = (string) ($res['json']['access_token'] ?? '');
    if ($res['status'] >= 400 || $token === '') {
        error_log('import photos : jeton Meta refusé, HTTP ' . $res['status'] . ' ' . (string) ($res['json']['error']['message'] ?? ''));
        throw new RuntimeException('Facebook a refusé la connexion : recommencez.');
    }
    return $token;
}

/** Lecture d'un point de l'API Graph : JSON décodé, ou RuntimeException. */
function mi_graph_get(string $url): array
{
    $res = oauth_http('GET', $url);
    if ($res['status'] >= 400) {
        error_log('import photos : Graph HTTP ' . $res['status'] . ' ' . (string) ($res['json']['error']['message'] ?? ''));
        throw new RuntimeException('Facebook n\'a pas permis de lire les publications.');
    }
    return $res['json'];
}

/** Toutes les lignes d'une liste paginée de Graph, jusqu'à $max. */
function mi_graph_list(string $url, callable $get, int $max): array
{
    $rows = [];
    $base = (string) parse_url($url, PHP_URL_HOST);
    for ($page = 0; $page < 5 && $url !== '' && count($rows) < $max; $page++) {
        $json = $get($url);
        $rows = array_merge($rows, array_values(array_filter((array) ($json['data'] ?? []), 'is_array')));
        $next = (string) ($json['paging']['next'] ?? '');
        $url = parse_url($next, PHP_URL_HOST) === $base ? $next : '';   // la page suivante reste chez Meta
    }
    return array_slice($rows, 0, $max);
}

/** Publication Instagram → publication normalisée (les vidéos sont ignorées, un carrousel donne plusieurs photos). */
function mi_from_instagram(array $m): ?array
{
    $children = (array) ($m['children']['data'] ?? []);
    $images = [];
    foreach ($children ?: [$m] as $c) {
        if (($c['media_type'] ?? '') !== 'VIDEO') $images[] = (string) ($c['media_url'] ?? '');
    }
    return mi_item('instagram', (string) ($m['id'] ?? ''), $images, (string) ($m['caption'] ?? ''), (int) strtotime((string) ($m['timestamp'] ?? '')), (string) ($m['permalink'] ?? ''));
}

/** Photo d'une page Facebook → publication normalisée (on garde la plus grande taille proposée). */
function mi_from_facebook_photo(array $p): ?array
{
    $best = '';
    $width = -1;
    foreach ((array) ($p['images'] ?? []) as $img) {
        if ((int) ($img['width'] ?? 0) > $width && !empty($img['source'])) {
            $width = (int) ($img['width'] ?? 0);
            $best = (string) $img['source'];
        }
    }
    return mi_item('facebook', (string) ($p['id'] ?? ''), [$best], (string) ($p['name'] ?? ''), (int) strtotime((string) ($p['created_time'] ?? '')), (string) ($p['link'] ?? ''));
}

/**
 * Photos des pages Facebook que la personne gère et des comptes Instagram professionnels qui y sont reliés.
 * $get : lecteur d'une adresse Graph (remplacé dans les tests).
 * Retourne ['items' => publications, 'accounts' => noms des pages et comptes lus].
 */
function mi_meta_fetch(string $token, ?callable $get = null): array
{
    $get ??= 'mi_graph_get';
    $url = static fn (string $path, array $q, string $t): string => mi_graph_base() . '/' . $path . '?' . http_build_query($q + ['access_token' => $t], '', '&', PHP_QUERY_RFC3986);

    $pages = mi_graph_list($url('me/accounts', ['fields' => 'id,name,access_token,instagram_business_account{id,username}', 'limit' => 25], $token), $get, 25);
    if (!$pages) throw new RuntimeException('Aucune page Facebook trouvée : connectez-vous avec le compte qui gère la page de votre commerce, et cochez-la dans la fenêtre de Facebook.');

    $items = [];
    $accounts = [];
    foreach ($pages as $p) {
        $pageToken = (string) ($p['access_token'] ?? '') ?: $token;
        $accounts[] = 'Facebook : ' . (string) ($p['name'] ?? $p['id'] ?? '');
        try {
            foreach (mi_graph_list($url(rawurlencode((string) $p['id']) . '/photos', ['type' => 'uploaded', 'fields' => 'id,name,images,created_time,link', 'limit' => 50], $pageToken), $get, MI_MAX_POSTS) as $row) {
                $items[] = mi_from_facebook_photo($row);
            }
        } catch (RuntimeException $e) {
            // Une page illisible n'empêche pas de lire les autres.
        }
        $ig = (array) ($p['instagram_business_account'] ?? []);
        if (empty($ig['id'])) continue;
        $accounts[] = 'Instagram : ' . (string) ($ig['username'] ?? $ig['id']);
        try {
            foreach (mi_graph_list($url(rawurlencode((string) $ig['id']) . '/media', ['fields' => 'id,caption,media_type,media_url,permalink,timestamp,children{media_type,media_url}', 'limit' => 50], $pageToken), $get, MI_MAX_POSTS) as $row) {
                $items[] = mi_from_instagram($row);
            }
        } catch (RuntimeException $e) {
        }
    }
    return ['items' => mi_sort_items($items), 'accounts' => $accounts];
}

// ── Site ou boutique en ligne existante ─────────────────────────────────────

/** Catalogue JSON publié par une boutique, ou null. */
function mi_site_json(string $url): ?array
{
    $res = site_analyzer_fetch($url, ['accept' => 'application/json', 'max_bytes' => 8388608, 'timeout' => 12]);
    $data = $res ? json_decode($res['body'], true) : null;
    return is_array($data) ? $data : null;
}

/** Produits d'une boutique Shopify (/products.json) : toutes les photos de chaque produit. */
function mi_from_shopify(array $payload, string $origin): array
{
    $items = [];
    foreach ((array) ($payload['products'] ?? []) as $p) {
        if (!is_array($p)) continue;
        $images = array_map(static fn ($i): string => (string) ($i['src'] ?? ''), (array) ($p['images'] ?? []));
        $items[] = mi_item('site', 'shopify-' . ($p['id'] ?? ''), $images, (string) ($p['title'] ?? ''), (int) strtotime((string) ($p['created_at'] ?? '')), $origin . '/products/' . rawurlencode((string) ($p['handle'] ?? '')));
    }
    return array_values(array_filter($items));
}

/** Produits d'une boutique WooCommerce (API Store publique). */
function mi_from_woocommerce(array $rows): array
{
    $items = [];
    foreach ($rows as $p) {
        if (!is_array($p)) continue;
        $images = array_map(static fn ($i): string => (string) ($i['src'] ?? ''), (array) ($p['images'] ?? []));
        $items[] = mi_item('site', 'woo-' . ($p['id'] ?? ''), $images, site_analyzer_text((string) ($p['name'] ?? ''), 200), 0, (string) ($p['permalink'] ?? ''));
    }
    return array_values(array_filter($items));
}

/** Fiches produit déclarées dans les données structurées (JSON-LD) d'une page. */
function mi_jsonld_products($node, array &$out, int $depth = 0): void
{
    if (!is_array($node) || $depth > 6) return;
    $type = (array) ($node['@type'] ?? []);
    if (in_array('Product', $type, true) && !empty($node['image'])) {
        $images = [];
        foreach (is_array($node['image']) && array_is_list($node['image']) ? $node['image'] : [$node['image']] as $img) {
            $images[] = is_array($img) ? (string) ($img['url'] ?? $img['contentUrl'] ?? '') : (string) $img;
        }
        $out[] = ['name' => (string) ($node['name'] ?? ''), 'images' => $images, 'url' => (string) ($node['url'] ?? '')];
        return;
    }
    foreach ($node as $child) mi_jsonld_products($child, $out, $depth + 1);
}

/** Photos d'une page web quelconque : fiches produit déclarées, puis images affichées (logos et pictogrammes écartés). */
function mi_from_html(string $html, string $pageUrl): array
{
    if (trim($html) === '') return [];
    $dom = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $xpath = new DOMXPath($dom);
    $abs = static fn (string $u): string => $u === '' ? '' : site_analyzer_resolve_url($pageUrl, $u);

    $items = [];
    $seen = [];
    $products = [];
    foreach ($xpath->query('//script[@type="application/ld+json"]') as $script) {
        mi_jsonld_products(json_decode(trim($script->textContent), true), $products);
    }
    foreach ($products as $p) {
        $images = array_map($abs, $p['images']);
        foreach ($images as $u) $seen[$u] = true;
        $items[] = mi_item('site', '', $images, site_analyzer_text($p['name'], 200), 0, $abs($p['url']) ?: $pageUrl);
    }

    $loose = [];
    foreach ($xpath->query('//meta[@property="og:image"]/@content') as $attr) $loose[] = [$attr->value, ''];
    foreach ($xpath->query('//img') as $img) {
        $w = (int) $img->getAttribute('width');
        $h = (int) $img->getAttribute('height');
        if (($w > 0 && $w < 200) || ($h > 0 && $h < 200)) continue;
        // Chargement différé : la vraie image est souvent ailleurs que dans « src » ; « srcset » propose plus grand.
        $src = $img->getAttribute('data-large_image') ?: $img->getAttribute('data-src') ?: $img->getAttribute('src');
        $best = 0;
        foreach (preg_split('/,\s+/', $img->getAttribute('data-srcset') ?: $img->getAttribute('srcset')) as $candidate) {
            if (preg_match('/^\s*(\S+)\s+(\d+)w/', $candidate, $m) && (int) $m[2] > $best) {
                $best = (int) $m[2];
                $src = $m[1];
            }
        }
        $loose[] = [$src, $img->getAttribute('alt')];
    }
    foreach ($loose as [$src, $alt]) {
        $u = str_starts_with((string) $src, 'data:') ? '' : $abs((string) $src);
        if ($u === '' || isset($seen[$u])) continue;
        $path = (string) parse_url($u, PHP_URL_PATH);
        if (preg_match('/\.(svg|gif|ico)$/i', $path) || preg_match('/logo|icon|sprite|placeholder|loader|avatar|pixel|badge|payment/i', basename($path))) continue;
        $seen[$u] = true;
        $items[] = mi_item('site', '', [$u], site_analyzer_text($alt, 200), 0, $pageUrl);
    }
    return array_slice(array_values(array_filter($items)), 0, MI_MAX_SITE_ITEMS);
}

/**
 * Photos d'un site à partir de son adresse : boutique Shopify ou WooCommerce (tout le catalogue, depuis l'accueil),
 * sinon les photos de la page indiquée.
 */
function mi_site_fetch(string $url): array
{
    $url = trim($url);
    if (!preg_match('#^https?://#i', $url)) $url = 'https://' . $url;
    if (!site_analyzer_url_valid($url)) throw new RuntimeException('Adresse non reconnue. Exemple : https://www.ma-boutique.fr');

    // Accueil : tout le catalogue si la boutique le publie. Sur une page précise, on ne lit qu'elle.
    if (trim((string) parse_url($url, PHP_URL_PATH), '/') === '') {
        $p = parse_url($url);
        $origin = strtolower($p['scheme'] . '://' . $p['host']) . (isset($p['port']) ? ':' . $p['port'] : '');
        $data = mi_site_json($origin . '/products.json?limit=250');
        $items = $data ? mi_from_shopify($data, $origin) : [];
        if (!$items) {
            $data = mi_site_json($origin . '/wp-json/wc/store/v1/products?per_page=100');
            $items = $data && array_is_list($data) ? mi_from_woocommerce($data) : [];
        }
        if ($items) return mi_sort_items(array_slice($items, 0, MI_MAX_SITE_ITEMS));
    }
    $res = site_analyzer_fetch($url, ['max_bytes' => 3145728, 'timeout' => 12]);
    if (!$res) throw new RuntimeException('Impossible de lire cette page : vérifiez l\'adresse (certains sites refusent la lecture automatique).');
    $items = mi_from_html($res['body'], $res['url']);
    if (!$items) throw new RuntimeException('Aucune photo trouvée sur cette page. Essayez la page d\'un rayon ou d\'un produit.');
    return mi_sort_items($items);
}

// ── Enregistrement ──────────────────────────────────────────────────────────

/** Télécharge les photos d'une publication : liste de JPEG (les images illisibles ou refusées sont laissées de côté). */
function mi_download_images(array $item, ?callable $download = null): array
{
    if ($download === null) {
        require_once __DIR__ . '/connectors.php';
        $download = 'connector_download_image';   // https public seulement, redimensionnée
    }
    $out = [];
    foreach ($item['images'] as $url) {
        $jpeg = $download($url);
        if ($jpeg !== null) $out[] = $jpeg;
    }
    return $out;
}

/** Range les photos dans la médiathèque. Retourne le nombre de photos ajoutées. */
function mi_save_to_media(array $item, array $jpegs): int
{
    require_once __DIR__ . '/connectors.php';
    $n = 0;
    foreach ($jpegs as $jpeg) {
        $path = connector_store_jpeg($jpeg, 'import-' . $item['source']);
        if ($path === null) continue;
        $label = mb_substr(trim((string) strtok($item['caption'], "\n")), 0, 80) ?: 'Photo ' . MI_SOURCES[$item['source']];
        add_media_item('photo', $path, $label, 'Importée — ' . MI_SOURCES[$item['source']]);
        $n++;
    }
    return $n;
}

/**
 * Ajoute une publication à l'import par lot (admin/batch-import.php) : une publication = une pièce, sa légende est gardée
 * pour la rédaction de la fiche. $batch : lot en cours ou null. Retourne le lot mis à jour.
 */
function mi_add_to_batch(?array $batch, array $item, array $jpegs, string $root): array
{
    if ($batch && ($batch['ai_processed_count'] ?? 0) < count($batch['sorted_paths'] ?? [])) {
        throw new RuntimeException('Un import par lot attend encore son regroupement : terminez-le (menu Import par lot) avant d\'en ajouter.');
    }
    if (!$jpegs) throw new RuntimeException('Aucune photo de cette publication n\'a pu être téléchargée.');

    if (!$batch) {
        $id = 'lot-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $batch = ['dir' => 'uploads/batch-import/' . $id, 'confirmed' => false, 'sorted_paths' => [], 'ai_chunk_groups' => [],
            'ai_processed_count' => 0, 'skipped_files' => [], 'groups' => [], 'captions' => []];
    }
    $dir = $root . '/' . $batch['dir'];
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    @touch($dir);   // le lot reste « récent » tant qu'on y ajoute (voir batch_import_cleanup_stale)

    $photos = [];
    foreach ($jpegs as $i => $jpeg) {
        $file = $item['id'] . '-' . $i . '-' . bin2hex(random_bytes(3)) . '.jpg';
        if (file_put_contents($dir . '/' . $file, $jpeg) !== false) $photos[] = $batch['dir'] . '/' . $file;
    }
    if (!$photos) throw new RuntimeException('Écriture des photos impossible sur le serveur.');

    $batch['sorted_paths'] = array_merge($batch['sorted_paths'], $photos);
    $batch['ai_chunk_groups'][] = $photos;
    $batch['ai_processed_count'] = count($batch['sorted_paths']);
    $batch['groups'][] = ['photos' => $photos, 'chosen_index' => 0, 'status' => 'pending', 'product_ref' => null, 'scores' => null];
    if ($item['caption'] !== '') $batch['captions'][$photos[0]] = $item['caption'];
    return $batch;
}

/** Légende publiée pour une pièce du lot ('' si elle ne vient pas d'un import). Suit les photos même après regroupement. */
function mi_batch_caption(array $batch, array $group): string
{
    $captions = [];
    foreach ($group['photos'] as $photo) {
        if (!empty($batch['captions'][$photo])) $captions[] = $batch['captions'][$photo];
    }
    return implode("\n", $captions);
}
