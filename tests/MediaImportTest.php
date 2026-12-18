<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/media-import.php';

final class MediaImportTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mi-' . bin2hex(random_bytes(4));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        rmdir($this->root);
    }

    public function testCarrouselInstagramSansVideo(): void
    {
        $item = mi_from_instagram(['id' => '1', 'caption' => 'Vase bleu', 'media_type' => 'CAROUSEL_ALBUM', 'media_url' => 'https://cdn.test/couverture.jpg',
            'timestamp' => '2026-05-01T10:00:00+0000', 'children' => ['data' => [
                ['media_type' => 'IMAGE', 'media_url' => 'https://cdn.test/a.jpg'],
                ['media_type' => 'VIDEO', 'media_url' => 'https://cdn.test/v.mp4'],
                ['media_type' => 'IMAGE', 'media_url' => 'https://cdn.test/b.jpg'],
            ]]]);
        $this->assertSame(['https://cdn.test/a.jpg', 'https://cdn.test/b.jpg'], $item['images']);
        $this->assertSame('Vase bleu', $item['caption']);
        $this->assertNull(mi_from_instagram(['id' => '2', 'media_type' => 'VIDEO', 'media_url' => 'https://cdn.test/v.mp4']));
    }

    public function testPagesFacebookEtInstagramReliesAvecPagination(): void
    {
        $asked = [];
        $get = function (string $url) use (&$asked): array {
            $asked[] = $url;
            $path = (string) parse_url($url, PHP_URL_PATH);
            if (str_ends_with($path, '/me/accounts')) {
                return ['data' => [['id' => '10', 'name' => 'Chez Lou', 'access_token' => 'PAGE', 'instagram_business_account' => ['id' => '20', 'username' => 'chezlou']]]];
            }
            if (str_ends_with($path, '/10/photos')) {
                if (str_contains($url, 'after=2')) return ['data' => [['id' => 'f2', 'images' => [['width' => 100, 'source' => 'https://cdn.test/f2.jpg']]]], 'paging' => ['next' => 'https://ailleurs.test/x']];
                return ['data' => [['id' => 'f1', 'created_time' => '2026-01-01T00:00:00+0000', 'images' => [
                    ['width' => 200, 'source' => 'https://cdn.test/petit.jpg'], ['width' => 2000, 'source' => 'https://cdn.test/grand.jpg'],
                ]]], 'paging' => ['next' => $url . '&after=2']];
            }
            return ['data' => [['id' => 'i1', 'media_type' => 'IMAGE', 'media_url' => 'https://cdn.test/i1.jpg', 'timestamp' => '2026-02-01T00:00:00+0000']]];
        };
        $found = mi_meta_fetch('USER', $get);

        $this->assertSame(['Facebook : Chez Lou', 'Instagram : chezlou'], $found['accounts']);
        $this->assertSame(['https://cdn.test/i1.jpg', 'https://cdn.test/grand.jpg', 'https://cdn.test/f2.jpg'], array_map(fn ($i) => $i['images'][0], $found['items']));
        $this->assertStringContainsString('access_token=PAGE', $asked[1]);
        $this->assertSame([], array_filter($asked, fn ($u) => str_contains($u, 'ailleurs.test')), 'une page suivante hors Meta n\'est jamais lue');
    }

    public function testSansPageFacebookMessageClair(): void
    {
        $this->expectException(RuntimeException::class);
        mi_meta_fetch('USER', fn () => ['data' => []]);
    }

    public function testBoutiqueShopify(): void
    {
        $items = mi_from_shopify(['products' => [
            ['id' => 1, 'title' => 'Lampe', 'handle' => 'lampe', 'images' => [['src' => 'https://cdn.test/1.jpg'], ['src' => '//cdn.test/2.jpg']]],
            ['id' => 2, 'title' => 'Sans photo', 'images' => []],
        ]], 'https://shop.test');
        $this->assertCount(1, $items);
        $this->assertSame(['https://cdn.test/1.jpg', 'https://cdn.test/2.jpg'], $items[0]['images']);
        $this->assertSame('Lampe', $items[0]['caption']);
    }

    public function testPageWebFichesEtImagesSansLogos(): void
    {
        $html = '<html><head><meta property="og:image" content="/img/chaise.jpg">'
            . '<script type="application/ld+json">{"@graph":[{"@type":"Product","name":"Chaise","image":["/img/chaise.jpg","/img/chaise-2.jpg"]}]}</script></head><body>'
            . '<img src="/img/logo.png"><img src="/img/picto.svg"><img src="/img/mini.jpg" width="40">'
            . '<img src="data:image/gif;base64,xx" data-src="/img/miroir-300.jpg" srcset="/img/miroir-300.jpg 300w, /img/miroir-900.jpg 900w" alt="Miroir doré">'
            . '</body></html>';
        $items = mi_from_html($html, 'https://site.test/rayon');

        $this->assertCount(2, $items);
        $this->assertSame(['https://site.test/img/chaise.jpg', 'https://site.test/img/chaise-2.jpg'], $items[0]['images']);
        $this->assertSame(['https://site.test/img/miroir-900.jpg'], $items[1]['images']);
        $this->assertSame('Miroir doré', $items[1]['caption']);
    }

    public function testImagesLocalesRefusees(): void
    {
        $this->assertNull(mi_item('site', 'x', ['file:///etc/passwd', 'javascript:alert(1)', '/relatif.jpg']));
    }

    public function testUnePublicationFaitUnePieceDuLot(): void
    {
        $a = mi_item('instagram', 'a', ['https://cdn.test/a1.jpg', 'https://cdn.test/a2.jpg'], 'Vase, 12 €');
        $b = mi_item('facebook', 'b', ['https://cdn.test/b.jpg']);
        $jpegs = mi_download_images($a, fn (string $u): ?string => 'octets');
        $batch = mi_add_to_batch(null, $a, $jpegs, $this->root);
        $batch = mi_add_to_batch($batch, $b, ['octets'], $this->root);

        $this->assertCount(2, $batch['groups']);
        $this->assertCount(2, $batch['groups'][0]['photos']);
        $this->assertSame(3, $batch['ai_processed_count']);
        foreach ($batch['sorted_paths'] as $p) $this->assertFileExists($this->root . '/' . $p);
        $this->assertSame('Vase, 12 €', mi_batch_caption($batch, $batch['groups'][0]));
        $this->assertSame('', mi_batch_caption($batch, $batch['groups'][1]));
    }

    public function testNeToucheAPasUnLotEnCoursDeRegroupement(): void
    {
        $this->expectException(RuntimeException::class);
        mi_add_to_batch(['dir' => 'uploads/batch-import/x', 'sorted_paths' => ['a.jpg'], 'ai_processed_count' => 0],
            mi_item('site', 'a', ['https://cdn.test/a.jpg']), ['octets'], $this->root);
    }
}
