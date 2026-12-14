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
}
