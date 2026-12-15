<?php

// Règles de fabrication d'une fiche, communes à toutes les boutiques du serveur et réglables dans le portail (Boutiques → Règles des fiches) :
//   - prix affiché = moyenne du mini et du maxi, arrondie à l'euro inférieur sous un seuil, au pas supérieur (5 €) à partir du seuil ;
//   - traitement des photos : consigne du packshot recentré, nombre de mises en situation, photos du shooting masquées ;
//   - échelle (photo cotée) : visible sur la fiche seulement si la boutique l'a cochée (réglage « échelle optionnelle »).
// Stockage : data/saas/fiche-rules.json (comme les commissions). Les boutiques lisent ce même fichier : aucune copie par boutique.

require_once __DIR__ . '/saas.php';

const FICHE_PACKSHOT_PROMPT = 'Show this EXACT object alone, as a clean e-commerce packshot on a plain pure white background: remove the background, the surface, the cloth, any hand and any shadow on the wall. '
    . 'Center it perfectly in the frame, upright, whole, with some white margin around it, filling about 70% of the height. '
    . 'If a part of the object is cut off, hidden or out of frame, reconstruct it faithfully and completely from the other views and the visible part. '
    . 'Keep the exact same shape, proportions, colors, glaze, patterns, ornaments and every real sign of wear, chip, crack or stain; do not redesign, embellish or invent anything. '
    . 'No text, no logo. Respond with the generated image only.';

const FICHE_SECOND_SCENE = 'autre décor : étagère en bois clair près d’une fenêtre, lumière douce du matin, ambiance différente de la première image';

function fiche_rules_defaults(): array
{
    return [
        'price_small_step' => 1,      // € : arrondi sous le seuil
        'price_big_from' => 30,       // € : seuil à partir duquel on arrondit au pas supérieur
        'price_big_step' => 5,        // € : arrondi à partir du seuil
        'packshot_prompt' => FICHE_PACKSHOT_PROMPT,
        'ambiance_count' => 2,        // mises en situation à créer par pièce
        'ambiance_extra_scene' => FICHE_SECOND_SCENE,   // consigne de décor des mises en situation suivantes
        'hide_shooting' => 1,         // 1 : seules les images traitées sont affichées
        'scale_optional' => 1,        // 1 : la photo d'échelle n'est montrée que si la fiche le demande
    ];
}

function fiche_rules_path(): string
{
    return saas_data_dir() . '/saas/fiche-rules.json';
}

/** Valeurs saisies ramenées à des valeurs sûres (bornes, texte nettoyé) ; les champs absents reprennent le défaut. */
function fiche_rules_clean(array $in): array
{
    $d = fiche_rules_defaults();
    $int = static fn ($v, int $min, int $max, int $def): int => is_numeric($v) ? max($min, min($max, (int) round((float) $v))) : $def;
    $text = static function ($v, string $def, int $max): string {
        $s = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $v));
        return $s === '' ? $def : mb_substr($s, 0, $max);
    };
    return [
        'price_small_step' => $int($in['price_small_step'] ?? null, 1, 50, $d['price_small_step']),
        'price_big_from' => $int($in['price_big_from'] ?? null, 1, 100000, $d['price_big_from']),
        'price_big_step' => $int($in['price_big_step'] ?? null, 1, 1000, $d['price_big_step']),
        'packshot_prompt' => $text($in['packshot_prompt'] ?? '', $d['packshot_prompt'], 2000),
        'ambiance_count' => $int($in['ambiance_count'] ?? null, 0, 4, $d['ambiance_count']),
        'ambiance_extra_scene' => $text($in['ambiance_extra_scene'] ?? '', $d['ambiance_extra_scene'], 300),
        'hide_shooting' => !empty($in['hide_shooting']) ? 1 : 0,
        'scale_optional' => !empty($in['scale_optional']) ? 1 : 0,
    ];
}

function fiche_rules(): array
{
    $f = fiche_rules_path();
    $saved = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    if (!is_array($saved)) return fiche_rules_defaults();
    // Les cases décochées n'existent pas dans un envoi de formulaire : le fichier les garde à 0, un champ absent reprend le défaut.
    return fiche_rules_clean($saved + ['hide_shooting' => 1, 'scale_optional' => 1]);
}

function fiche_rules_save(array $in): bool
{
    $dir = dirname(fiche_rules_path());
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return false;
    $tmp = fiche_rules_path() . '.tmp' . getmypid();
    $json = json_encode(fiche_rules_clean($in), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) return false;
    return @rename($tmp, fiche_rules_path());
}

/** Prix affiché d'une pièce d'après son mini et son maxi : « 35 € ». Moyenne arrondie vers le bas (jamais au-dessus de la moyenne). */
function fiche_price_from_range(float $min, float $max, ?array $rules = null): string
{
    $rules ??= fiche_rules();
    if ($max < $min) [$min, $max] = [$max, $min];
    $avg = ($min + $max) / 2;
    $step = $avg >= $rules['price_big_from'] ? $rules['price_big_step'] : $rules['price_small_step'];
    $price = (int) (floor(round($avg, 4) / $step) * $step);
    return max(0, $price) . ' €';
}

/** Consigne du packshot recentré. */
function fiche_packshot_prompt(): string
{
    return fiche_rules()['packshot_prompt'];
}

/** La photo d'échelle est-elle réservée aux fiches qui la demandent ? */
function fiche_scale_optional(): bool
{
    return !empty(fiche_rules()['scale_optional']);
}
