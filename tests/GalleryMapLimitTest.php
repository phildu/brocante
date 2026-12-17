<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/galleries.php';

/**
 * Plan d'une galerie : le nombre d'éléments est plafonné (1 500), au-delà les éléments en trop sont ignorés.
 */
final class GalleryMapLimitTest extends TestCase
{
    private function plan(int $n): array
    {
        $items = [];
        for ($i = 0; $i < $n; $i++) {
            $d = $i * 0.00001;
            $items[] = ['id' => sprintf('a%05d', $i), 'kind' => 'polygon', 'role' => 'slot', 'num' => (string) ($i + 1),
                'pts' => [[45.78 + $d, 4.89], [45.78 + $d, 4.8901], [45.7801 + $d, 4.8901], [45.7801 + $d, 4.89]]];
        }
        return gallery_map_normalize(['center' => [45.78, 4.89], 'zoom' => 18, 'items' => $items]);
    }

    public function testNineHundredSlotsAreKept(): void
    {
        self::assertCount(950, $this->plan(950)['items']);
    }

    public function testLimitIsEnforced(): void
    {
        self::assertSame(1500, GALLERY_MAP_MAX_ITEMS);
        self::assertCount(1500, $this->plan(1600)['items']);
    }
}
