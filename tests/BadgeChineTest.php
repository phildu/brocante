<?php

use PHPUnit\Framework\TestCase;

final class BadgeChineTest extends TestCase
{
    public function testMentionChineRetireeUneSeuleFois(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE products (badge TEXT)');
        $pdo->exec("INSERT INTO products VALUES ('Chiné'), ('Promo')");

        product_badge_drop_chine($pdo);
        self::assertSame(['', 'Promo'], $pdo->query('SELECT badge FROM products')->fetchAll(PDO::FETCH_COLUMN));

        // Une saisie volontaire faite ensuite est conservée.
        $pdo->exec("INSERT INTO products VALUES ('Chiné')");
        product_badge_drop_chine($pdo);
        self::assertContains('Chiné', $pdo->query('SELECT badge FROM products')->fetchAll(PDO::FETCH_COLUMN));
    }
}
