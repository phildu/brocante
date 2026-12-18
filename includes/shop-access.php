<?php

// Plan d'accès à une boutique installée dans une galerie (marché aux puces) : étape 1, de la position du visiteur jusqu'à une entrée
// (itinéraire IGN ou Google Maps, voir includes/locate.php) ; étape 2, à pied de cette entrée jusqu'à la boutique, calculée et dessinée
// d'après le plan de la galerie saisi dans le portail (entrées, emplacements, secteurs, parkings). Aucun fond de carte pour l'étape 2 :
// un SVG produit par le serveur, imprimable.

require_once __DIR__ . '/galleries.php';

/** Coût d'un pas selon ce que le plan dit du sol traversé. */
const SHOP_ACCESS_COSTS = ['way' => 0.7, 'free' => 1.0, 'parking' => 2.0, 'outside' => 4.0, 'excluded' => 8.0, 'slot' => 25.0];
const SHOP_ACCESS_MAX_CELLS = 90000;

/** Entrées du plan (repères « Entrée / sortie » qui ne sont pas des sorties), l'entrée principale d'abord. -> [['id','label','pt']] */
function shop_access_entrances(array $map): array
{
    $out = [];
    foreach ((array) ($map['items'] ?? []) as $it) {
        if (($it['usage'] ?? '') !== 'acces' || empty($it['pts'])) continue;
        $label = trim((string) ($it['label'] ?? ''));
        if (preg_match('/sortie/iu', $label) && !preg_match('/entr[ée]e/iu', $label)) continue;
        $out[] = ['id' => (string) $it['id'], 'label' => $label !== '' ? $label : 'Entrée', 'pt' => gallery_map_centroid($it['pts'])];
    }
    usort($out, static fn ($a, $b) => (int) !preg_match('/principale/iu', $a['label']) <=> (int) !preg_match('/principale/iu', $b['label']));
    return $out;
}

/**
 * Où est la boutique sur le plan : l'élément qui lui est affecté, sinon l'emplacement dont le numéro est le stand saisi pour elle,
 * sinon le point exact enregistré dans la boutique s'il tombe dans le marché. -> ['id','pt','num','sector'] ou null.
 */
function shop_access_target(array $map, string $slug, ?array $point = null): ?array
{
    $items = (array) ($map['items'] ?? []);
    $found = null;
    foreach ($items as $it) {
        if (($it['shop'] ?? '') !== $slug || in_array($it['role'] ?? '', ['zone', 'territoire', 'secteur'], true)) continue;
        if ($found === null || ($it['role'] ?? '') === 'slot') $found = $it;
    }
    $stand = trim((string) ($map['places'][$slug]['stand'] ?? ''));
    if ($found === null && $stand !== '') {
        foreach ($items as $it) if (($it['role'] ?? '') === 'slot' && mb_strtolower((string) $it['num']) === mb_strtolower($stand)) { $found = $it; break; }
    }
    if ($found !== null) {
        $pt = gallery_map_centroid($found['pts']);
        $res = ['id' => (string) $found['id'], 'pt' => $pt, 'num' => (string) ($found['num'] ?? ''), 'sector' => ''];
    } elseif ($point !== null && isset($point['lat'], $point['lng'])) {
        $inside = false;
        foreach ($items as $it) {
            if (($it['role'] ?? '') === 'territoire' && gallery_map_contains($it['pts'], (float) $point['lat'], (float) $point['lng'])) $inside = true;
        }
        if (!$inside) return null;
        $res = ['id' => '', 'pt' => [(float) $point['lat'], (float) $point['lng']], 'num' => $stand, 'sector' => ''];
    } else {
        return null;
    }
    $area = null;
    foreach (gallery_map_sectors($map) as $sec) {
        if (gallery_map_contains($sec['pts'], $res['pt'][0], $res['pt'][1]) && ($area === null || $sec['area'] < $area)) {
            $area = $sec['area'];
            $res['sector'] = $sec['name'];
        }
    }
    return $res;
}

/** Projection locale en mètres autour d'un point : [lat, lng] -> [x vers l'est, y vers le nord]. */
function shop_access_xy(array $p, array $origin): array
{
    return [($p[1] - $origin[1]) * 111320.0 * cos(deg2rad($origin[0])), ($p[0] - $origin[0]) * 111320.0];
}

/**
 * Chemin à pied entre deux points du plan, qui contourne les emplacements et préfère les voies : A* sur une grille d'environ 1 m.
 * Un emplacement reste franchissable à coût élevé, pour toujours proposer un chemin sur un plan très serré.
 * -> liste de points [x, y] en mètres (projection autour de $from).
 */
function shop_access_route(array $map, array $from, array $to, string $targetId = ''): array
{
    $xy = static fn (array $p): array => shop_access_xy($p, $from);
    $start = [0.0, 0.0];
    $end = $xy($to);
    $polys = [];
    $lines = [];
    $all = [$start, $end];
    $hasGround = false;
    foreach ((array) ($map['items'] ?? []) as $it) {
        $role = (string) ($it['role'] ?? '');
        $usage = (string) ($it['usage'] ?? '');
        if (($it['kind'] ?? '') === 'line') {
            if ($usage === 'circulation') $lines[] = array_map($xy, $it['pts']);
            continue;
        }
        if (($it['kind'] ?? '') !== 'polygon' || $role === 'secteur') continue;
        if ($role === 'territoire') { $class = 'free'; $hasGround = true; }
        elseif ($role === 'zone') $class = ['circulation' => 'way', 'parking' => 'parking', 'exclu' => 'excluded'][$usage] ?? '';
        else $class = (string) $it['id'] === $targetId ? 'free' : 'slot';
        if ($class === '') continue;
        $pts = array_map($xy, $it['pts']);
        $polys[$class][] = $pts;
        if ($role === 'territoire') array_push($all, ...$pts);
    }
    $xs = array_column($all, 0);
    $ys = array_column($all, 1);
    $minX = min($xs) - 8;
    $minY = min($ys) - 8;
    $w = max($xs) + 8 - $minX;
    $h = max($ys) + 8 - $minY;
    if ($w * $h > 4.0e7) return [$start, $end];        // plan aberrant (plusieurs kilomètres) : trait direct
    $cell = max(1.0, sqrt($w * $h / SHOP_ACCESS_MAX_CELLS));
    $cols = (int) ceil($w / $cell) + 1;
    $rows = (int) ceil($h / $cell) + 1;
    $grid = array_fill(0, $cols * $rows, SHOP_ACCESS_COSTS[$hasGround ? 'outside' : 'free']);

    // Remplissage, du moins prioritaire au plus prioritaire : sol, voies, parkings, zones exclues, emplacements, boutique visée.
    $paint = static function (array $poly, float $cost) use (&$grid, $minX, $minY, $cell, $cols, $rows): void {
        $px = array_column($poly, 0);
        $py = array_column($poly, 1);
        $asLatLng = array_map(static fn ($p) => [$p[1], $p[0]], $poly);
        for ($r = max(0, (int) floor((min($py) - $minY) / $cell)); $r <= min($rows - 1, (int) ceil((max($py) - $minY) / $cell)); $r++) {
            for ($c = max(0, (int) floor((min($px) - $minX) / $cell)); $c <= min($cols - 1, (int) ceil((max($px) - $minX) / $cell)); $c++) {
                if (gallery_map_contains($asLatLng, $minY + $r * $cell, $minX + $c * $cell)) $grid[$r * $cols + $c] = $cost;
            }
        }
    };
    if ($hasGround) foreach ($polys['free'] ?? [] as $p) $paint($p, SHOP_ACCESS_COSTS['free']);
    foreach (['way', 'parking', 'excluded', 'slot'] as $class) foreach ($polys[$class] ?? [] as $p) $paint($p, SHOP_ACCESS_COSTS[$class]);
    foreach ($lines as $line) {
        for ($i = 1; $i < count($line); $i++) {
            $steps = max(1, (int) ceil(hypot($line[$i][0] - $line[$i - 1][0], $line[$i][1] - $line[$i - 1][1]) / $cell));
            for ($s = 0; $s <= $steps; $s++) {
                $c = (int) round(($line[$i - 1][0] + ($line[$i][0] - $line[$i - 1][0]) * $s / $steps - $minX) / $cell);
                $r = (int) round(($line[$i - 1][1] + ($line[$i][1] - $line[$i - 1][1]) * $s / $steps - $minY) / $cell);
                if ($c >= 0 && $c < $cols && $r >= 0 && $r < $rows) $grid[$r * $cols + $c] = SHOP_ACCESS_COSTS['way'];
            }
        }
    }

    $index = static fn (array $p): int => (int) round(($p[1] - $minY) / $cell) * $cols + (int) round(($p[0] - $minX) / $cell);
    $src = $index($start);
    $dst = $index($end);
    $dc = $dst % $cols;
    $dr = intdiv($dst, $cols);
    $best = [$src => 0.0];
    $prev = [];
    $done = [];
    $queue = new SplPriorityQueue();
    $queue->insert($src, 0.0);
    while (!$queue->isEmpty()) {
        $cur = $queue->extract();
        if ($cur === $dst) break;
        if (isset($done[$cur])) continue;
        $done[$cur] = true;
        $cc = $cur % $cols;
        $cr = intdiv($cur, $cols);
        for ($y = -1; $y <= 1; $y++) {
            for ($x = -1; $x <= 1; $x++) {
                $nc = $cc + $x;
                $nr = $cr + $y;
                if ((!$x && !$y) || $nc < 0 || $nr < 0 || $nc >= $cols || $nr >= $rows) continue;
                $n = $nr * $cols + $nc;
                if (isset($done[$n])) continue;
                $g = $best[$cur] + ($x && $y ? M_SQRT2 : 1.0) * ($grid[$cur] + $grid[$n]) / 2;
                if (isset($best[$n]) && $best[$n] <= $g) continue;
                $best[$n] = $g;
                $prev[$n] = $cur;
                $queue->insert($n, -($g + hypot($nc - $dc, $nr - $dr) * SHOP_ACCESS_COSTS['way']));
            }
        }
    }
    if ($src !== $dst && !isset($prev[$dst])) return [$start, $end];
    $path = [];
    for ($n = $dst; $n !== $src; $n = $prev[$n]) $path[] = $n;
    $path[] = $src;
    $path = array_reverse($path);

    // Redressement : d'un point on va directement au plus loin possible, tant que le trait droit ne coûte pas plus que le chemin suivi
    // et ne traverse aucun sol pire que lui (sinon il couperait à travers les emplacements).
    $point = static fn (int $n): array => [$minX + ($n % $cols) * $cell, $minY + intdiv($n, $cols) * $cell];
    $clear = static function (int $from, int $to, float $worst) use (&$grid, &$best, $point, $index, $cell): bool {
        $a = $point($from);
        $b = $point($to);
        $len = hypot($b[0] - $a[0], $b[1] - $a[1]);
        $steps = max(1, (int) ceil($len / ($cell / 4)));
        $cost = 0.0;
        for ($s = 0; $s < $steps; $s++) {
            $t = ($s + 0.5) / $steps;
            $v = $grid[$index([$a[0] + ($b[0] - $a[0]) * $t, $a[1] + ($b[1] - $a[1]) * $t])];
            if ($v > $worst) return false;
            $cost += $v * $len / $steps / $cell;
        }
        return $cost <= $best[$to] - $best[$from] + 0.5;
    };
    $out = [$start];
    $anchor = 0;
    $worst = $grid[$path[0]];
    for ($i = 1; $i < count($path); $i++) {
        $worst = max($worst, $grid[$path[$i]]);
        if ($i > $anchor + 1 && !$clear($path[$anchor], $path[$i], $worst)) {
            $anchor = $i - 1;
            $out[] = $point($path[$anchor]);
            $worst = max($grid[$path[$anchor]], $grid[$path[$i]]);
        }
    }
    $out[] = $end;
    return $out;
}

/** Longueur (m) d'un chemin de points [x, y]. */
function shop_access_length(array $path): float
{
    $m = 0.0;
    for ($i = 1; $i < count($path); $i++) $m += hypot($path[$i][0] - $path[$i - 1][0], $path[$i][1] - $path[$i - 1][1]);
    return $m;
}

/** Consignes à pied : « Avancez d'environ 40 m », « Tournez à droite, puis environ 15 m »… Les petits écarts sont fondus dans la ligne droite. */
function shop_access_steps(array $path): array
{
    $legs = [];
    for ($i = 1; $i < count($path); $i++) {
        $dx = $path[$i][0] - $path[$i - 1][0];
        $dy = $path[$i][1] - $path[$i - 1][1];
        $len = hypot($dx, $dy);
        if ($len < 0.1) continue;
        $head = rad2deg(atan2($dx, $dy));
        $turn = $legs ? fmod($head - $legs[count($legs) - 1]['head'] + 540, 360) - 180 : 0.0;
        if ($legs && (abs($turn) < 35 || $len < 4)) {
            $legs[count($legs) - 1]['len'] += $len;
            continue;
        }
        $legs[] = ['head' => $head, 'turn' => $turn, 'len' => $len];
    }
    $steps = [];
    foreach ($legs as $i => $l) {
        $m = max(5, (int) (round($l['len'] / 5) * 5));
        if ($i === 0) { $steps[] = 'Depuis l\'entrée, avancez d\'environ ' . $m . ' m'; continue; }
        $side = $l['turn'] > 0 ? 'à droite' : 'à gauche';
        $steps[] = (abs($l['turn']) > 150 ? 'Faites demi-tour' : 'Tournez ' . $side) . ', puis environ ' . $m . ' m';
    }
    return $steps;
}

/** Plan de l'étape 2, nord en haut : contour du marché, secteurs, parkings, emplacements, trajet, entrée et boutique. */
function shop_access_svg(array $map, array $entrance, array $target, array $path, string $shopName): string
{
    $from = $entrance['pt'];
    $end = $path[count($path) - 1];
    $xs = array_column($path, 0);
    $ys = array_column($path, 1);
    $span = max(max($xs) - min($xs), (max($ys) - min($ys)) * 1.4, 50.0) + 30;
    $vw = 800;
    $vh = 560;
    $k = $vw / $span;
    $cx = (min($xs) + max($xs)) / 2;
    $cy = (min($ys) + max($ys)) / 2;
    $k = min($k, $vh / (max($ys) - min($ys) + 30));
    $at = static fn (array $p): array => [round($vw / 2 + ($p[0] - $cx) * $k, 1), round($vh / 2 - ($p[1] - $cy) * $k, 1)];
    $pts = static fn (array $list): string => implode(' ', array_map(static fn ($p) => implode(',', $at($p)), $list));
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $text = static fn (array $p, string $label, string $class, string $anchor = 'middle'): string
        => '<text class="' . $class . '" x="' . $p[0] . '" y="' . $p[1] . '" text-anchor="' . $anchor . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</text>';

    $layers = ['ground' => '', 'sector' => '', 'parking' => '', 'slot' => '', 'labels' => ''];
    foreach ((array) ($map['items'] ?? []) as $it) {
        if (($it['kind'] ?? '') !== 'polygon') continue;
        $local = array_map(static fn ($p) => shop_access_xy($p, $from), $it['pts']);
        $role = (string) ($it['role'] ?? '');
        $center = $at(shop_access_xy(gallery_map_centroid($it['pts']), $from));
        $visible = $center[0] > 30 && $center[0] < $vw - 30 && $center[1] > 20 && $center[1] < $vh - 20;
        if ($role === 'territoire') $layers['ground'] .= '<polygon class="sa-ground" points="' . $pts($local) . '"/>';
        elseif ($role === 'secteur') {
            $color = preg_match('/^#[0-9a-f]{6}$/i', (string) ($it['color'] ?? '')) ? $it['color'] : '#b5502e';
            $layers['sector'] .= '<polygon class="sa-sector" fill="' . $color . '" stroke="' . $color . '" points="' . $pts($local) . '"/>';
            if ($visible && ($it['label'] ?? '') !== '') $layers['labels'] .= $text($center, (string) $it['label'], 'sa-name');
        } elseif ($role === 'zone') {
            if (($it['usage'] ?? '') !== 'parking') continue;
            $layers['parking'] .= '<polygon class="sa-parking" points="' . $pts($local) . '"/>';
            if ($visible) $layers['labels'] .= $text($center, (string) ($it['label'] ?: 'Parking'), 'sa-name sa-name-park');
        } else {
            $layers['slot'] .= '<polygon class="sa-slot' . ((string) $it['id'] === $target['id'] ? ' sa-slot-target' : '') . '" points="' . $pts($local) . '"/>';
        }
    }

    $a = $at($path[0]);
    $b = $at($end);
    $bar = $span > 160 ? 50 : ($span > 70 ? 20 : 10);
    $label = $shopName . ($target['num'] !== '' ? ' · n° ' . $target['num'] : '');
    $side = static fn (array $p): string => $p[0] < $vw * 0.2 ? 'start' : ($p[0] > $vw * 0.8 ? 'end' : 'middle');
    return '<svg class="shop-access-plan" viewBox="0 0 ' . $vw . ' ' . $vh . '" role="img" aria-label="' . $e('Trajet à pied de ' . $entrance['label'] . ' jusqu\'à ' . $label) . '">'
        . '<style>.sa-ground{fill:#fff;stroke:#777;stroke-width:1.5;stroke-dasharray:3 5}.sa-sector{fill-opacity:.12;stroke-width:1.5;stroke-dasharray:8 4}'
        . '.sa-parking{fill:#e8e8e8;stroke:#999;stroke-dasharray:4 4}.sa-slot{fill:#efe9df;stroke:#a89f90;stroke-width:.8}.sa-slot-target{fill:#c0392b;stroke:#7d1f15;stroke-width:2}'
        . '.sa-route{fill:none;stroke:#1769d0;stroke-width:6;stroke-linejoin:round;stroke-linecap:round;stroke-dasharray:1 11}'
        . '.sa-name,.sa-point{font:600 13px system-ui,sans-serif;fill:#444;paint-order:stroke;stroke:#fff;stroke-width:4px;stroke-linejoin:round}'
        . '.sa-name-park{fill:#666;font-weight:500}.sa-point{font-size:16px;font-weight:700;fill:#111}</style>'
        . '<rect width="' . $vw . '" height="' . $vh . '" fill="#f6f3ec"/>'
        . $layers['ground'] . $layers['sector'] . $layers['parking'] . $layers['slot']
        . '<polyline class="sa-route" points="' . $pts($path) . '"/>'
        . $layers['labels']
        . '<circle cx="' . $a[0] . '" cy="' . $a[1] . '" r="11" fill="#2e8b57" stroke="#fff" stroke-width="3"/>'
        . $text([$a[0], $a[1] > $vh - 40 ? $a[1] - 20 : $a[1] + 30], $entrance['label'], 'sa-point', $side($a))
        . '<circle cx="' . $b[0] . '" cy="' . $b[1] . '" r="9" fill="#c0392b" stroke="#fff" stroke-width="3"/>'
        . $text([$b[0], $b[1] < 40 ? $b[1] + 30 : $b[1] - 18], $label, 'sa-point', $side($b))
        . '<g transform="translate(20,' . ($vh - 22) . ')"><path d="M0 0H' . round($bar * $k, 1) . '" stroke="#222" stroke-width="3"/>' . $text([0, -8], $bar . ' m', 'sa-name', 'start') . '</g>'
        . '<g transform="translate(' . ($vw - 28) . ',44)"><path d="M0 -26 L9 4 L0 -3 L-9 4Z" fill="#222"/>' . $text([0, 22], 'N', 'sa-point') . '</g>'
        . '</svg>';
}

/**
 * Accès à la boutique $slug : première galerie ouverte dont elle est membre et dont le plan a une entrée.
 * $entranceId : entrée choisie par le visiteur (sinon la principale). -> ['gallery','map','entrances','entrance','target'] ou null.
 */
function shop_access_find(string $slug, string $entranceId = '', ?array $point = null): ?array
{
    if ($slug === '') return null;
    require_once __DIR__ . '/gallery-offers.php';
    foreach (gallery_list() as $g) {
        if (!go_is_live($g) || empty($g['map']) || (function_exists('gm_enabled') && !gm_enabled($g, 'carte'))) continue;
        $member = false;
        foreach ($g['members'] as $m) if ($m['type'] === 'local' && $m['slug'] === $slug) $member = true;
        if (!$member || !($entrances = shop_access_entrances($g['map']))) continue;
        $entrance = $entrances[0];
        foreach ($entrances as $x) if ($x['id'] === $entranceId) $entrance = $x;
        return ['gallery' => $g, 'map' => $g['map'], 'entrances' => $entrances, 'entrance' => $entrance,
            'target' => shop_access_target($g['map'], $slug, $point)];
    }
    return null;
}

/** Étape 2 sous la carte « Nous trouver » : choix de l'entrée, consignes à pied, plan et impression. */
function shop_access_html(array $access, string $shopName): string
{
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $out = '<div class="shop-access" id="acces-boutique">'
        . '<h2>Étape 2 — De l\'entrée à la boutique, à pied</h2>'
        . '<p class="shop-access-where">' . $e($shopName) . ' · ' . $e($access['gallery']['name']);
    $target = $access['target'];
    if ($target) {
        if ($target['sector'] !== '') $out .= ' · ' . $e($target['sector']);
        if ($target['num'] !== '') $out .= ' · emplacement ' . $e($target['num']);
    }
    $out .= '</p>';
    if (count($access['entrances']) > 1) {
        $out .= '<nav class="shop-access-entrances" aria-label="Choisir l\'entrée">';
        foreach ($access['entrances'] as $x) {
            $out .= '<a href="?entree=' . rawurlencode($x['id']) . '#acces-boutique"' . ($x['id'] === $access['entrance']['id'] ? ' aria-current="true"' : '') . '>' . $e($x['label']) . '</a>';
        }
        $out .= '</nav>';
    }
    if (!$target) {
        return $out . '<p>La position de la boutique n\'est pas encore indiquée sur le plan : demandez-la à l\'accueil ou contactez la boutique.</p></div>';
    }
    $path = shop_access_route($access['map'], $access['entrance']['pt'], $target['pt'], $target['id']);
    $meters = shop_access_length($path);
    $out .= '<p><strong>Environ ' . (int) (round($meters / 5) * 5) . ' m</strong>, soit ' . max(1, (int) ceil($meters / 70)) . ' min à pied.</p><ol>';
    foreach (shop_access_steps($path) as $step) $out .= '<li>' . $e($step) . '</li>';
    $out .= '<li>Vous êtes arrivé : ' . $e($shopName) . '</li></ol>'
        . shop_access_svg($access['map'], $access['entrance'], $target, $path, $shopName)
        . '<p class="shop-access-note">Trajet indicatif, tracé d\'après le plan du marché : suivez les allées.</p>'
        . '<button type="button" class="shop-locate-btn shop-locate-btn-alt" data-access-print>Imprimer le plan d\'accès</button>';
    return $out . '</div>';
}
