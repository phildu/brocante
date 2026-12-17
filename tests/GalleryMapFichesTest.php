<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/galleries.php';

/**
 * Plan d'une galerie : fiches vendeurs sur les emplacements (nom, description, site, réseaux ; jamais d'e-mail ni de téléphone).
 */
final class GalleryMapFichesTest extends TestCase
{
    private function item(array $extra): array
    {
        $it = ['id' => 'abcd1234', 'kind' => 'polygon', 'role' => 'slot', 'num' => 'D7',
            'pts' => [[45.78, 4.89], [45.78, 4.8901], [45.7801, 4.8901], [45.7801, 4.89]]];
        return gallery_map_normalize(['center' => [45.78, 4.89], 'zoom' => 18, 'items' => [$extra + $it]])['items'][0];
    }

    public function testFicheIsKeptAndCleaned(): void
    {
        $it = $this->item(['fiches' => [[
            'name' => ' Madeleine et Suzanne ', 'desc' => 'Mobilier rénové', 'site' => 'https://www.exemple.fr', 'facebook' => 'javascript:alert(1)',
            'instagram' => 'https://www.instagram.com/x/', 'email' => 'secret@exemple.fr', 'phone' => '0600000000',
        ]]]);
        self::assertSame([['name' => 'Madeleine et Suzanne', 'desc' => 'Mobilier rénové', 'site' => 'https://www.exemple.fr', 'facebook' => '', 'instagram' => 'https://www.instagram.com/x/']], $it['fiches']);
    }

    public function testFicheWithoutNameIsDroppedAndListIsCapped(): void
    {
        $f = static fn ($n) => ['name' => $n];
        self::assertSame([], $this->item(['fiches' => [['desc' => 'sans nom']]])['fiches']);
        self::assertCount(3, $this->item(['fiches' => [$f('a'), $f('b'), $f('c'), $f('d')]])['fiches']);
    }

    public function testZonesHaveNoFiches(): void
    {
        self::assertSame([], $this->item(['role' => 'secteur', 'fiches' => [['name' => 'x']]])['fiches']);
    }
}
