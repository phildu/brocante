<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/galleries.php';
require_once __DIR__ . '/../includes/shop-access.php';

/** Plan d'accès à une boutique dans un marché : entrées proposées, position de la boutique, trajet à pied d'après le plan. */
final class ShopAccessTest extends TestCase
{
    /** Point [lat, lng] à x mètres à l'est et y mètres au nord de l'origine du plan d'essai. */
    private static function at(float $x, float $y): array
    {
        return [48.0 + $y / 111320.0, 2.0 + $x / (111320.0 * cos(deg2rad(48.0)))];
    }

    private static function rect(float $x1, float $y1, float $x2, float $y2): array
    {
        return [self::at($x1, $y1), self::at($x2, $y1), self::at($x2, $y2), self::at($x1, $y2)];
    }

    private function plan(): array
    {
        return gallery_map_normalize([
            'places' => ['lea' => ['stand' => 'a2']],
            'items' => [
                ['kind' => 'polygon', 'role' => 'territoire', 'pts' => self::rect(-5, -5, 60, 40)],
                ['kind' => 'polygon', 'role' => 'secteur', 'label' => 'Halle', 'pts' => self::rect(30, -2, 55, 30)],
                // Une rangée d'emplacements barre le chemin direct : on la contourne par le nord.
                ['kind' => 'polygon', 'role' => 'slot', 'num' => 'M1', 'pts' => self::rect(20, -5, 24, 25)],
                ['kind' => 'polygon', 'role' => 'slot', 'num' => 'A1', 'shop' => 'paul', 'pts' => self::rect(40, 8, 44, 12)],
                ['kind' => 'polygon', 'role' => 'slot', 'num' => 'A2', 'pts' => self::rect(48, 8, 52, 12)],
                ['kind' => 'marker', 'usage' => 'acces', 'id' => 'sortie01', 'label' => 'Sortie parking', 'pts' => [self::at(0, 30)]],
                ['kind' => 'marker', 'usage' => 'acces', 'id' => 'entree02', 'label' => 'Entrée déballage', 'pts' => [self::at(0, 20)]],
                ['kind' => 'marker', 'usage' => 'acces', 'id' => 'entree01', 'label' => 'Entrée principale', 'pts' => [self::at(0, 10)]],
            ],
        ], ['paul', 'lea']);
    }

    public function testEntrancesSkipExitsAndPutMainFirst(): void
    {
        $this->assertSame(['entree01', 'entree02'], array_column(shop_access_entrances($this->plan()), 'id'));
    }

    public function testTargetFromAssignedSlotThenStandThenPoint(): void
    {
        $plan = $this->plan();
        $paul = shop_access_target($plan, 'paul');
        $this->assertSame(['A1', 'Halle'], [$paul['num'], $paul['sector']]);
        $this->assertSame('A2', shop_access_target($plan, 'lea')['num']);
        [$lat, $lng] = self::at(10, 10);
        $this->assertSame('', shop_access_target($plan, 'zoe', ['lat' => $lat, 'lng' => $lng])['num']);
        $this->assertNull(shop_access_target($plan, 'zoe', ['lat' => 45.0, 'lng' => 2.0]));
        $this->assertNull(shop_access_target($plan, 'zoe'));
    }

    public function testRouteGoesAroundSlots(): void
    {
        $plan = $this->plan();
        $entrance = shop_access_entrances($plan)[0];
        $target = shop_access_target($plan, 'paul');
        $path = shop_access_route($plan, $entrance['pt'], $target['pt'], $target['id']);
        $this->assertGreaterThan(2, count($path));
        $this->assertGreaterThan(14.5, max(array_column($path, 1)), 'le trajet doit passer au nord de la rangée M1');
        $this->assertGreaterThan(48, shop_access_length($path));
        $this->assertLessThan(70, shop_access_length($path));
        $this->assertStringStartsWith('Depuis l\'entrée', shop_access_steps($path)[0]);
        $svg = shop_access_svg($plan, $entrance, $target, $path, 'Chez <Paul>');
        $this->assertNotFalse(simplexml_load_string($svg));
        $this->assertStringContainsString('Chez &lt;Paul&gt; · n° A1', $svg);
    }
}
