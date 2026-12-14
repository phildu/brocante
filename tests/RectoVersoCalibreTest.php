<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/recto-verso-calibre.php';

final class RectoVersoCalibreTest extends TestCase
{
    public function testBothSidesShowTheObjectAtTheSameHeight(): void
    {
        $make = static function (int $x0, int $y0, int $x1, int $y1): GdImage {
            $img = imagecreatetruecolor(400, 400);
            imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
            imagefilledrectangle($img, $x0, $y0, $x1, $y1, imagecolorallocate($img, 0, 0, 0));
            return $img;
        };
        [$front, $back] = recto_verso_calibrate_images($make(100, 100, 300, 300), $make(180, 180, 220, 220), __DIR__ . '/../assets/fonts/Poppins-SemiBold.ttf');
        $this->assertSame(imagesx($front), imagesx($back));
        $this->assertEqualsWithDelta(cutout_object_box($front)[3], cutout_object_box($back)[3], 4);
    }

    public function testBackLabelsAreRecognised(): void
    {
        $this->assertSame(1, preg_match(RECTO_VERSO_BACK, 'Détourée (fond blanc, approx. IA) — Dos'));
        $this->assertSame(0, preg_match(RECTO_VERSO_BACK, 'Détourée (fond blanc, approx. IA) — Photo principale'));
    }
}
