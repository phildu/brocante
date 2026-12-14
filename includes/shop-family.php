<?php

// Boutiques connexes : une boutique principale peut s'adjoindre des boutiques à part entière (catalogue, réglages, design,
// panier et paiement propres). Le seul lien est la clé « parent_shop » du tenant.php de la boutique rattachée.

require_once __DIR__ . '/tenant.php';
require_once __DIR__ . '/unified-auth.php';
require_once __DIR__ . '/tenant-factory.php';

const SHOP_FAMILY_MAX_CHILDREN = 5;

/** Boutique principale de la famille de $slug (elle-même si elle n'est rattachée à aucune). $shops : tenant_list(). */
function family_root(string $slug, array $shops): string
{
    $parent = (string) ($shops[$slug]['parent_shop'] ?? '');
    return $parent !== '' && $parent !== $slug && isset($shops[$parent]) && (string) ($shops[$parent]['parent_shop'] ?? '') === ''
        ? $parent : $slug;
}

/** Boutiques de la famille (identifiant => configuration), la principale en tête. */
function family_members(string $slug, ?array $shops = null): array
{
    $shops ??= tenant_list();
    if (!isset($shops[$slug])) return [];
    $root = family_root($slug, $shops);
    $members = [$root => $shops[$root]];
    foreach ($shops as $key => $config) {
        if ($key !== $root && family_root($key, $shops) === $root) $members[$key] = $config;
    }
    return $members;
}

/** Adresse publique d'une boutique de la famille, sans barre finale. */
function family_shop_url(array $config): string
{
    $url = ua_shop_origin($config);
    // Depuis le sous-domaine d'une boutique, « sous-domaine/autre » resterait sur la première : on repart du domaine de base.
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $current = share_origin();
    if ($host !== '' && $config['slug'] !== tenant_slug() && tenant_from_host($host) !== '' && $url === $current . '/' . $config['slug']) {
        $url = substr($current, 0, -strlen($host)) . tenant_base_host($host) . '/' . $config['slug'];
    }
    return $url;
}

/** Liens du bandeau « Nos boutiques » : vide tant qu'il n'y a pas au moins une autre boutique ouverte au public. */
function family_public_links(string $slug): array
{
    try {
        $members = family_members($slug);
    } catch (Throwable $e) {
        return []; // la configuration invalide d'un commerce ne doit pas fermer les autres boutiques
    }
    $links = [];
    foreach ($members as $key => $config) {
        if ($key !== $slug && !shop_state_is_public(shop_state_load($key))) continue;
        $links[] = ['slug' => $key, 'name' => (string) $config['name'], 'url' => family_shop_url($config) . '/index.php', 'current' => $key === $slug];
    }
    return count($links) > 1 ? $links : [];
}

/** Les deux boutiques ont-elles le même compte principal (identifiant et mot de passe) ? */
function family_same_login(array $a, array $b): bool
{
    $user = mb_strtolower(trim((string) ($a['admin_user'] ?? '')));
    if ($user === '' || $user !== mb_strtolower(trim((string) ($b['admin_user'] ?? '')))) return false;
    $pa = ua_shop_main_password($a, ua_shop_db($a));
    $pb = ua_shop_main_password($b, ua_shop_db($b));
    return $pa !== '' && $pb !== '' && (hash_equals($pa, $pb) || password_verify($pa, $pb) || password_verify($pb, $pa));
}

/**
 * Adresse qui ouvre l'administration d'une autre boutique de la famille. Sans mot de passe seulement si les deux boutiques
 * ont le même compte principal (jeton à usage unique, voir sso.php) ; sinon, sa page de connexion.
 * L'appelant vérifie que la session est celle du compte principal.
 */
function family_switch_url(string $from, string $to): ?string
{
    $members = family_members($from);
    if ($from === $to || !isset($members[$from], $members[$to])) return null;
    $login = family_shop_url($members[$to]) . '/admin/login.php';
    if (!family_same_login($members[$from], $members[$to])) return $login;
    $token = ua_ticket_create(['space' => 'shop', 'tenant' => $to, 'role' => 'admin', 'account_id' => null, 'email' => '', 'name' => '', 'remember' => false]);
    return $token === null ? $login : family_shop_url($members[$to]) . '/sso.php?t=' . $token;
}

/**
 * Crée une boutique rattachée à $parentSlug : même compte principal, mêmes coordonnées, identité légale et offre.
 * $form : name, categories (séparées par des virgules), design (« copy » ou clé d'un modèle), parent_appearance et
 * parent_legal viennent de l'appelant (base de la boutique principale). Retourne l'identifiant créé.
 */
function family_create(string $parentSlug, array $form, ?array $appearance = null, array $legal = [], array $contact = []): string
{
    $shops = tenant_list();
    $parent = $shops[$parentSlug] ?? null;
    if ($parent === null) throw new InvalidArgumentException('Boutique principale introuvable.');
    if (family_root($parentSlug, $shops) !== $parentSlug) {
        throw new InvalidArgumentException('Créez la nouvelle boutique depuis votre boutique principale.');
    }
    if (count(family_members($parentSlug, $shops)) > SHOP_FAMILY_MAX_CHILDREN) {
        throw new InvalidArgumentException('Vous avez atteint le nombre maximum de boutiques connexes (' . SHOP_FAMILY_MAX_CHILDREN . ').');
    }
    $name = mb_substr(trim((string) ($form['name'] ?? '')), 0, 80);
    if ($name === '') throw new InvalidArgumentException('Donnez un nom à la nouvelle boutique.');
    $password = ua_shop_main_password($parent, ua_shop_db($parent));
    if ($password === '' || trim((string) $parent['admin_user']) === '') {
        throw new InvalidArgumentException("Le compte principal de cette boutique n'est pas défini.");
    }
    if (password_get_info($password)['algo'] === null) $password = password_hash($password, PASSWORD_DEFAULT);

    $base = slugify_portail($name);
    $slug = $base;
    // Un identifiant qui porte le nom d'un dossier ou fichier de la racine serait injoignable (voir tenant_from_path()).
    for ($i = 2; is_dir(PORTAIL_ROOT . "/tenants/$slug") || file_exists(PORTAIL_ROOT . "/$slug"); $i++) {
        $slug = "$base-$i";
    }

    $categories = array_values(array_filter(array_map('trim', explode(',', (string) ($form['categories'] ?? ''))), 'strlen'));
    $design = (string) ($form['design'] ?? 'copy');
    $preset = [
        'parent_shop' => $parentSlug,
        'admin_user' => (string) $parent['admin_user'],
        'admin_password' => $password,
        'sales_enabled' => (bool) $parent['sales_enabled'],
    ];
    if (!empty($parent['admin_email'])) $preset['admin_email'] = (string) $parent['admin_email'];
    if ($design === 'copy') {
        foreach (['template', 'colors', 'colors_dark', 'fonts', 'fonts_url'] as $key) {
            if (isset($parent[$key])) $preset[$key] = $parent[$key];
        }
    }

    create_tenant_from_form([
        'name' => $name,
        'slug' => $slug,
        'template' => $design === 'copy' ? '' : $design,
        'presence_mode' => $parent['presence_mode'] ?? 'online',
        'item_limit' => (int) ($parent['item_limit'] ?? 0),
        'cat' => $categories ?: ['Divers'],
        // Remplacés par le compte de la boutique principale ($preset), mais exigés par le formulaire de création.
        'admin_user' => 'admin',
        'admin_password' => bin2hex(random_bytes(12)),
        'address' => (string) ($contact['address'] ?? ''),
        'hours' => (string) ($contact['hours'] ?? ''),
        'delivery' => (string) ($contact['delivery'] ?? ''),
        'legal_company' => (string) ($legal['company'] ?? ''),
        'legal_siret' => (string) ($legal['siret'] ?? ''),
        'legal_email' => (string) ($legal['email'] ?? ''),
        'legal_phone' => (string) ($legal['phone'] ?? ''),
        'legal_director' => (string) ($legal['director'] ?? ''),
        'legal_kind' => (string) ($legal['kind'] ?? ''),
    ], null, $preset);

    // Design copié : les réglages faits dans Administration → Apparence priment sur le tenant.php, ils suivent aussi.
    if ($design === 'copy' && $appearance !== null) {
        $pdo = ua_shop_db(tenant_load($slug));
        $pdo?->prepare('INSERT INTO settings (name, value) VALUES (\'appearance\', ?) ON CONFLICT(name) DO UPDATE SET value = excluded.value')
            ->execute([json_encode($appearance, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }
    // Une boutique principale en test ou en pause n'ouvre pas une boutique publique.
    $state = shop_state_load($parentSlug);
    if (!shop_state_is_public($state) || $state['gesture'] !== null) shop_state_save($slug, $state);
    return $slug;
}

/** Boutiques vers lesquelles le compte principal de $slug peut déplacer un article : même famille et même compte principal. */
function family_move_targets(string $slug): array
{
    $members = family_members($slug);
    if (!isset($members[$slug])) return [];
    return array_filter($members, static fn (array $config, string $key): bool => $key !== $slug && family_same_login($members[$slug], $config), ARRAY_FILTER_USE_BOTH);
}

/** Rayons d'une boutique quelconque : univers adaptés dans son administration, sinon ceux de son tenant.php. */
function family_categories(array $config): array
{
    $pdo = ua_shop_db($config);
    if ($pdo !== null) {
        try {
            $list = json_decode((string) $pdo->query("SELECT value FROM settings WHERE name = 'universes'")->fetchColumn(), true);
            if (is_array($list) && $list) return array_values($list);
        } catch (Throwable $e) {
        }
    }
    return array_values((array) ($config['categories'] ?? []));
}

/**
 * Déplace la fiche $ref (texte, prix, photos) de la base $from vers la base $to, dans le rayon $category. Les fichiers photo
 * restent en place : uploads/ est commun aux boutiques. Retourne la référence attribuée dans la boutique d'arrivée.
 */
function family_move_product_rows(PDO $from, PDO $to, string $ref, array $category, int $itemLimit = 0): string
{
    $stmt = $from->prepare('SELECT * FROM products WHERE ref = ?');
    $stmt->execute([$ref]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$product) throw new InvalidArgumentException('Article introuvable.');
    if ((int) $product['stock'] <= 0) throw new InvalidArgumentException('Une pièce vendue reste dans la boutique qui l’a vendue.');
    if (!empty($product['source_id'])) {
        throw new InvalidArgumentException('Cet article vient d’une boutique connectée : il serait réimporté ici à la prochaine synchronisation.');
    }
    $stmt = $from->prepare('SELECT * FROM product_photos WHERE product_ref = ? ORDER BY id');
    $stmt->execute([$ref]);
    $photos = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Colonnes ajoutées à la volée dans la boutique de départ et pas encore dans l'autre : créées pour ne rien perdre.
    foreach (['products' => [$product], 'product_photos' => $photos] as $table => $rows) {
        $have = $to->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_COLUMN, 1);
        foreach ($from->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC) as $column) {
            $name = $column['name'];
            if (in_array($name, $have, true) || !array_filter($rows, static fn (array $r): bool => $r[$name] !== null)) continue;
            $to->exec("ALTER TABLE $table ADD COLUMN $name {$column['type']}"
                . ($column['dflt_value'] !== null ? ($column['notnull'] ? ' NOT NULL' : '') . ' DEFAULT ' . $column['dflt_value'] : ''));
        }
    }
    $insert = static function (string $table, array $row) use ($to): void {
        $row = array_intersect_key($row, array_flip($to->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_COLUMN, 1)));
        $to->prepare("INSERT INTO $table (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')
            ->execute(array_values($row));
    };

    $to->beginTransaction();
    try {
        if ($itemLimit > 0 && (int) $to->query('SELECT COUNT(*) FROM products WHERE stock > 0')->fetchColumn() >= $itemLimit) {
            throw new InvalidArgumentException("La boutique d’arrivée a atteint sa limite de $itemLimit articles.");
        }
        $n = (int) $to->query('SELECT MAX(CAST(ref AS INTEGER)) FROM products')->fetchColumn() + 1;
        $newRef = $n < 100 ? str_pad((string) $n, 3, '0', STR_PAD_LEFT) : (string) $n;

        $row = array_diff_key($product, array_flip(['source_id', 'external_id', 'external_url', 'synced_at']));
        $row['ref'] = $newRef;
        if ($row['cat'] !== $category['key']) $row['icon'] = $category['icon'] ?? $row['icon'];
        $row['cat'] = $category['key'];
        $row['featured'] = 0;
        $row['sort_order'] = (int) $to->query('SELECT MAX(sort_order) FROM products')->fetchColumn() + 1;
        $insert('products', $row);

        $ids = [];
        foreach ($photos as $photo) {
            $old = (int) $photo['id'];
            unset($photo['id']);
            $photo['product_ref'] = $newRef;
            if (!empty($photo['cutout_of'])) $photo['cutout_of'] = $ids[(int) $photo['cutout_of']] ?? null;
            $insert('product_photos', $photo);
            $ids[$old] = (int) $to->lastInsertId();
        }
        $to->commit();
    } catch (Throwable $e) {
        $to->rollBack();
        throw $e;
    }
    $from->prepare('DELETE FROM product_photos WHERE product_ref = ?')->execute([$ref]);
    $from->prepare('DELETE FROM products WHERE ref = ?')->execute([$ref]);
    return $newRef;
}

/** Bloc « Nos autres boutiques » de l'accueil ; vide s'il n'y a aucune autre boutique ouverte au public. */
function family_cta_html(string $slug): string
{
    $others = array_filter(family_public_links($slug), static fn (array $link): bool => !$link['current']);
    if (!$others) return '';
    $html = '<section class="shop-family-cta"><div class="wrap"><p class="eyebrow">Nos autres boutiques</p><h2>Poursuivez la visite</h2><p>';
    foreach ($others as $link) {
        $html .= '<a class="btn btn-primary" href="' . htmlspecialchars($link['url'], ENT_QUOTES) . '">' . htmlspecialchars($link['name'], ENT_QUOTES) . ' →</a>';
    }
    return $html . '</p></div></section>';
}
