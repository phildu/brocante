<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/scale-photo.php';

final class ScalePhotoTest extends TestCase
{
    public function testLengthIsVerticalForClothesHorizontalForObjects(): void
    {
        $this->assertSame(['v' => 35, 'h' => 40], scale_photo_dimensions('M · long. env. 35 cm · larg. env. 40 cm', 'vetements'));
        $this->assertSame(['h' => 35], scale_photo_dimensions('Longueur env. 35 cm', 'sport'));
        $this->assertSame([], scale_photo_dimensions('M (probable)', 'vetements'));
    }

    public function testDimensionsAreDrawnAroundTheObject(): void
    {
        $img = imagecreatetruecolor(300, 300);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        imagefilledrectangle($img, 100, 80, 200, 220, imagecolorallocate($img, 0, 0, 0));
        imagefilledrectangle($img, 0, 0, 5, 5, imagecolorallocate($img, 0, 0, 0)); // tache en coin : ignorée
        $font = __DIR__ . '/../assets/fonts/Poppins-SemiBold.ttf';
        $jpeg = scale_photo_render($img, ['v' => 35, 'h' => 25], $font);
        $this->assertSame(366, getimagesizefromstring($jpeg)[0]);
        $this->assertNull(scale_photo_render($img, [], $font));
    }
}
