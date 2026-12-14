<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/shop-family.php';

final class ShopFamilyTest extends TestCase
{
    private function shop(string $slug, string $parent = '', string $password = 'secret-local', string $user = 'naty'): array
    {
        return ['slug' => $slug, 'name' => $slug, 'parent_shop' => $parent, 'admin_user' => $user, 'admin_password' => $password, 'db_file' => "data/test-absent-$slug.db"];
    }

    public function testFamilyGathersMainShopThenRelatedOnes(): void
    {
        $shops = ['disques' => $this->shop('disques', 'fripe'), 'fripe' => $this->shop('fripe'), 'autre' => $this->shop('autre')];
        $this->assertSame('fripe', family_root('disques', $shops));
        $this->assertSame(['fripe', 'disques'], array_keys(family_members('disques', $shops)));
        $this->assertSame(['autre'], array_keys(family_members('autre', $shops)));
    }

    public function testMissingOrChainedParentIsIgnored(): void
    {
        $shops = ['a' => $this->shop('a', 'disparue'), 'b' => $this->shop('b'), 'c' => $this->shop('c', 'b'), 'd' => $this->shop('d', 'c')];
        $this->assertSame('a', family_root('a', $shops));
        $this->assertSame('d', family_root('d', $shops));
    }

    public function testSameLoginNeedsSameUserAndPassword(): void
    {
        $hash = password_hash('secret-local', PASSWORD_DEFAULT);
        $this->assertTrue(family_same_login($this->shop('a'), $this->shop('b', 'a', $hash)));
        $this->assertFalse(family_same_login($this->shop('a'), $this->shop('b', 'a', 'autre-mot')));
        $this->assertFalse(family_same_login($this->shop('a'), $this->shop('b', 'a', 'secret-local', 'bob')));
        $this->assertFalse(family_same_login($this->shop('a', '', ''), $this->shop('b', 'a', '')));
    }

    public function testMoveCarriesProductAndPhotosThenEmptiesSource(): void
    {
        $open = static function (): PDO {
            $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('CREATE TABLE products (ref TEXT PRIMARY KEY, name TEXT, cat TEXT, icon TEXT, price TEXT, featured INTEGER, stock INTEGER, sort_order INTEGER)');
            $pdo->exec('CREATE TABLE product_photos (id INTEGER PRIMARY KEY AUTOINCREMENT, product_ref TEXT, path TEXT, cutout_of INTEGER)');
            return $pdo;
        };
        $from = $open();
        $to = $open();
        $from->exec('ALTER TABLE products ADD COLUMN brand TEXT');
        $from->exec("INSERT INTO products VALUES ('001', 'Vinyle', 'fripes', 'ic-vase', '5 €', 1, 1, 0, 'Pathé'), ('002', 'Vendue', 'fripes', '', '1 €', 0, 0, 1, NULL)");
        $from->exec("INSERT INTO product_photos (id, product_ref, path, cutout_of) VALUES (7, '001', 'uploads/a.jpg', NULL), (8, '001', 'uploads/b.jpg', 7)");
        $to->exec("INSERT INTO products VALUES ('004', 'Déjà là', 'cd', '', '2 €', 0, 1, 3)");

        $ref = family_move_product_rows($from, $to, '001', ['key' => 'vinyles', 'icon' => 'ic-pot']);

        $this->assertSame('005', $ref);
        $moved = $to->query("SELECT name, cat, icon, brand, featured FROM products WHERE ref = '005'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['Vinyle', 'vinyles', 'ic-pot', 'Pathé', 0], array_values($moved));
        $photos = $to->query("SELECT id, cutout_of FROM product_photos WHERE product_ref = '005' ORDER BY id")->fetchAll(PDO::FETCH_NUM);
        $this->assertSame($photos[0][0], $photos[1][1]);
        $this->assertSame(1, (int) $from->query('SELECT COUNT(*) FROM products')->fetchColumn());
        $this->assertSame(0, (int) $from->query('SELECT COUNT(*) FROM product_photos')->fetchColumn());

        $this->expectException(InvalidArgumentException::class);
        family_move_product_rows($from, $to, '002', ['key' => 'vinyles']);
    }
}
