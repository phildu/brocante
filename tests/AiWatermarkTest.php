<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/ai-watermark.php';

final class AiWatermarkTest extends TestCase
{
    public function testWatermarkedCopyKeepsTheOriginalAsSource(): void
    {
        $root = sys_get_temp_dir() . '/wm' . bin2hex(random_bytes(4));
        mkdir($root);
        $img = imagecreatetruecolor(400, 300);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        imagejpeg($img, "$root/a.jpg");

        $new = ai_watermark_file('a.jpg', $root);
        $this->assertSame('a-ia.jpg', $new);
        $marked = imagecreatefromjpeg("$root/$new");
        $this->assertLessThan(200, imagecolorat($marked, 385, 290) & 255);
        $this->assertSame($new, ai_watermark_file($new, $root)); // jamais deux fois
        $this->assertSame("$root/a.jpg", ai_clean_path("$root/a-ia.jpg"));
        $this->assertSame('absent.jpg', ai_watermark_file('absent.jpg', $root));
        array_map('unlink', glob("$root/*"));
        rmdir($root);
    }
}
