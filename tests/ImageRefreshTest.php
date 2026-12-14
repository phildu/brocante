<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/image-refresh.php';

final class ImageRefreshTest extends TestCase
{
    public function testSizeAndCategoryDriveTheImages(): void
    {
        $product = ['size_text' => 'M', 'nature' => 'vetements', 'sous_categorie' => 'robes', 'price' => '8 €'];
        $this->assertSame(image_inputs_of($product), image_inputs_of(['price' => '9 €'] + $product));
        $this->assertNotSame(image_inputs_of($product), image_inputs_of(['size_text' => 'L'] + $product));
    }
}
