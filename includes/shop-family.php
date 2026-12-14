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
