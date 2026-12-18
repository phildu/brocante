<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/grand-bazar.php';

final class GrandBazarTest extends TestCase
{
    private function data(): array
    {
        $p = static fn (string $shop, string $ref, string $cat, ?int $cents, int $at): array => [
            'shop' => $shop, 'ref' => $ref, 'name' => "Article $ref", 'description' => '', 'cat_label' => $cat,
            'price_cents' => $cents, 'created_at' => $at,
        ];
        return [
            'shops' => ['a' => ['name' => 'Alpha', 'count' => 2], 'b' => ['name' => 'Bêta', 'count' => 1]],
            'products' => [$p('a', '1', 'Vases', 500, 10), $p('a', '2', 'Livres', null, 30), $p('b', '1', 'Vases', 200, 20)],
        ];
    }

    private function settings(array $s = []): array
    {
        return grand_bazar_normalize($s);
    }

    public function testClosedAndCompleteByDefault(): void
    {
        $s = $this->settings();
        $this->assertFalse($s['published']);
        $this->assertCount(3, grand_bazar_select($this->data(), $s)['products']);
    }

    public function testExclusionsByShopCategoryAndProduct(): void
    {
        $byShop = grand_bazar_select($this->data(), $this->settings(['excluded_shops' => ['a']]));
        $this->assertSame(['b'], array_keys($byShop['shops']));
        $byCat = grand_bazar_select($this->data(), $this->settings(['excluded_cats' => ['Vases']]));
        $this->assertSame(['a'], array_keys($byCat['shops']));
        $this->assertSame(1, $byCat['shops']['a']['count']);
        // Même référence dans deux boutiques : seul l'article visé disparaît.
        $byRef = grand_bazar_select($this->data(), $this->settings(['excluded_products' => ['a:1']]));
        $this->assertSame(['a:2', 'b:1'], array_map(static fn ($p) => $p['shop'] . ':' . $p['ref'], $byRef['products']));
    }

    public function testSearchFiltersAndSort(): void
    {
        $data = $this->data();
        $keys = static fn (array $l): array => array_map(static fn ($p) => $p['shop'] . $p['ref'], $l);
        $this->assertSame(['a2', 'b1', 'a1'], $keys(grand_bazar_filter($data, '', '', '', 'recent')));
        $this->assertSame(['b1', 'a1', 'a2'], $keys(grand_bazar_filter($data, '', '', '', 'prix-asc')));
        $this->assertSame(['b1'], $keys(grand_bazar_filter($data, 'bêta', '', '', 'recent')));
        $this->assertSame(['a1'], $keys(grand_bazar_filter($data, '', 'a', 'Vases', 'recent')));
    }

    public function testShopChoiceKeepsExclusionsNotOnScreen(): void
    {
        $after = grand_bazar_shop_choice(['a:1', 'a:9', 'b:1'], 'a', ['1', '2'], ['2', '777']);
        sort($after);
        $this->assertSame(['a:2', 'a:9', 'b:1'], $after);
    }
}
