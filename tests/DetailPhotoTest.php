<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/detail-photo.php';

final class DetailPhotoTest extends TestCase
{
    public function testSquareStaysInsideThePhoto(): void
    {
        $box = detail_square('```json {"x": 0.99, "y": 0, "l": 5} ```', 1000, 2000);
        $this->assertSame(['x' => 400, 'y' => 0, 'width' => 600, 'height' => 600], $box);
        $this->assertSame(350, detail_square('rien', 1000, 2000)['width']);
    }

    public function testFlatImageIsBlurryCheckerboardIsNot(): void
    {
        $img = imagecreatetruecolor(256, 256);
        imagefill($img, 0, 0, imagecolorallocate($img, 120, 120, 120));
        $this->assertLessThan(DETAIL_SHARPNESS_MIN, detail_sharpness($img));
        for ($i = 0; $i < 256; $i += 8) imagefilledrectangle($img, $i, 0, $i + 3, 255, imagecolorallocate($img, 0, 0, 0));
        $this->assertGreaterThan(DETAIL_SHARPNESS_MIN, detail_sharpness($img));
    }
}
