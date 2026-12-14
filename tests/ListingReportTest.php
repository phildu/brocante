<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/listing-report.php';

final class ListingReportTest extends TestCase
{
    public function testLevelsAndPlatformRequirements(): void
    {
        $product = ['name' => 'Haltère', 'description' => 'Description à compléter.', 'price' => '12 €', 'nature' => 'sport', 'etat' => '',
            'size_text' => 'long. env. 35 cm', 'weight_grams' => 0, 'brand' => 'Domyos', 'colors' => '', 'materials' => 'fonte'];
        $rows = listing_product_report($product, ['brand' => 'Domyos', 'materials' => 'acier']);
        $this->assertSame('manquant', $rows['weight_grams']['level']);
        $this->assertSame('manquant', $rows['description']['level']);
        $this->assertSame('estime', $rows['size_text']['level']);
        $this->assertSame('verifie', $rows['brand']['level']);
        $this->assertSame('probable', $rows['materials']['level']); // modifié depuis la vérification
        $this->assertArrayNotHasKey('colors', $rows); // pas un vêtement
        $this->assertContains('Poids (g)', listing_missing_for($rows, 'leboncoin', 1));
        $this->assertContains('Photo réelle', listing_missing_for($rows, 'vinted', 0));
    }

    public function testPhotoOriginIsSpelledOut(): void
    {
        $this->assertStringStartsWith('Photo originale', photo_origin('Photo principale', false));
        $this->assertStringContainsString('détourée par IA', photo_origin('Détourée (fond blanc, approx. IA) — dos', true));
        $this->assertStringContainsString('Mise en situation', photo_origin('Ambiance', true));
    }
}
