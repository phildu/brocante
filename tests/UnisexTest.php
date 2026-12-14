<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/unisex.php';

final class UnisexTest extends TestCase
{
    public function testWordingAndForcedGender(): void
    {
        $this->assertTrue(product_is_unisex(['name' => 'Sweat unisexe']));
        $product = ['name' => 'Sweat', 'nature' => 'vetements', 'sous_categorie' => 'pulls'];
        $this->assertFalse(product_is_unisex($product));
        $this->assertStringStartsWith('a man wearing', ambiance_scene(['genre' => 'man'] + $product)['en']);
        $this->assertStringStartsWith('a woman wearing', ambiance_scene(['genre' => 'woman'] + $product)['en']);
    }
}
