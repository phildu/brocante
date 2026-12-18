<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/gallery-merchants.php';

/** Annuaire des marchands : ni e-mail ni téléphone, liens http(s) seulement, publication explicite, import .zip. */
final class GalleryMerchantsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gmd-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        putenv('BROCANTE_GALLERIES_DIR=' . $this->dir);
    }

    protected function tearDown(): void
    {
        gmd_delete_all('essai-annuaire');
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
        putenv('BROCANTE_GALLERIES_DIR');
    }

    public function testContactsAndUnsafeLinksAreRemoved(): void
    {
        $m = gmd_normalize(['name' => ' Broc ', 'desc' => 'Vinyles +33(0)6 81 02 96 09 – nom@exemple.fr années 1950-1970', 'site' => 'javascript:alert(1)',
            'instagram' => 'https://www.instagram.com/x/', 'email' => 'a@b.fr', 'phone' => '0600000000', 'shot' => '../../etc/passwd', 'goods' => ['Musique', 'Musique', '']]);
        self::assertSame('Vinyles – années 1950-1970', $m['desc']);
        self::assertSame(['', 'https://www.instagram.com/x/', ''], [$m['site'], $m['instagram'], $m['shot']]);
        self::assertSame(['Musique'], $m['goods']);
        self::assertArrayNotHasKey('email', $m);
        self::assertArrayNotHasKey('phone', $m);
        self::assertNull(gmd_normalize(['desc' => 'sans nom']));
    }

    public function testPlanVendorIsLinkedToItsSheet(): void
    {
        $list = array_map('gmd_normalize', [['name' => 'Jean', 'places' => ['A3']], ['name' => 'Ô Déco'], ['name' => 'Jean', 'places' => ['V14']]]);
        $anchors = gmd_anchors($list);
        self::assertSame(['m-jean', 'm-o-deco', 'm-jean-2'], $anchors);
        self::assertSame(2, gmd_find($list, 'JEAN ', 'V14'));
        self::assertNull(gmd_find($list, 'Jean'));   // homonymes sans emplacement : on ne devine pas
        self::assertSame(1, gmd_find($list, 'Ô déco', 'Z9'));
        self::assertNull(gmd_find($list, 'Stand à louer', 'A3'));
    }

    public function testNothingPersonalIsPublishedWithoutConsent(): void
    {
        $sheet = gmd_normalize(['name' => 'A', 'places' => ['B2'], 'desc' => 'Texte', 'site' => 'https://exemple.fr', 'goods' => ['Art']]);
        $hidden = gmd_publishable($sheet, false);
        self::assertSame(['', '', ''], [$hidden['desc'], $hidden['site'], $hidden['instagram']]);
        self::assertSame(['A', ['B2'], ['Art']], [$hidden['name'], $hidden['places'], $hidden['goods']]);
        self::assertSame('Texte', gmd_publishable($sheet, true)['desc']);

        gmd_save('essai-annuaire', ['published' => true, 'merchants' => [$sheet]]);
        self::assertFalse(gmd_consent_record('essai-annuaire', 'inconnu@', 'a@b.fr', 'X'));
        self::assertTrue(gmd_consent_record('essai-annuaire', gmd_id($sheet), 'a@b.fr', 'A'));
        self::assertFalse(gmd_consent_record('essai-annuaire', gmd_id($sheet), 'autre@b.fr', 'A'));
        self::assertSame('a@b.fr', gmd_consents('essai-annuaire')['a@B2']['email']);
        self::assertTrue(gmd_consent_revoke('essai-annuaire', 'a@B2'));
        self::assertSame([], gmd_consents('essai-annuaire'));
    }

    public function testPlanKeepsOneLinkWithoutConsent(): void
    {
        $fiche = ['name' => 'A', 'desc' => 'Texte', 'site' => 'https://exemple.fr', 'instagram' => 'https://www.instagram.com/a/', 'facebook' => 'https://facebook.com/a'];
        $open = gmd_plan_fiche($fiche, false);
        self::assertSame(['', 'https://exemple.fr', '', ''], [$open['desc'], $open['site'], $open['instagram'], $open['facebook']]);
        $insta = gmd_plan_fiche(['site' => 'http://@compte'] + $fiche, false);
        self::assertSame(['', 'https://www.instagram.com/a/'], [$insta['site'], $insta['instagram']]);
        self::assertSame($fiche, gmd_plan_fiche($fiche, true));
    }

    public function testImportStoresLogos(): void
    {
        $img = imagecreatetruecolor(600, 600);
        ob_start(); imagepng($img); $png = ob_get_clean();
        $zipPath = $this->dir . '/l.zip';
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('annuaire.json', json_encode(['merchants' => [['name' => 'A', 'logo' => 'logos/a.png']]]));
        $zip->addFromString('logos/a.png', $png);
        $zip->close();
        gmd_import_zip('essai-annuaire', $zipPath);
        $logo = dirname(__DIR__) . '/' . gmd_load('essai-annuaire')['merchants'][0]['logo'];
        self::assertFileExists($logo);
        self::assertSame(120, getimagesize($logo)[1]);
        gmd_delete_all('essai-annuaire');
        self::assertFileDoesNotExist($logo);
    }

    public function testImportKeepsItHiddenUntilPublished(): void
    {
        $img = imagecreatetruecolor(1280, 800);
        ob_start(); imagejpeg($img); $jpg = ob_get_clean();
        $zipPath = $this->dir . '/a.zip';
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('annuaire.json', json_encode(['merchants' => [['name' => 'A', 'capture' => 'captures/a.jpg'], ['name' => 'B', 'capture' => '../x.jpg'], ['desc' => 'rien']]]));
        $zip->addFromString('captures/a.jpg', $jpg);
        $zip->close();

        self::assertSame(['merchants' => 2, 'shots' => 1], gmd_import_zip('essai-annuaire', $zipPath));
        $data = gmd_load('essai-annuaire');
        $shot = dirname(__DIR__) . '/' . $data['merchants'][0]['shot'];
        self::assertFileExists($shot);
        self::assertSame(640, getimagesize($shot)[0]);
        self::assertFalse(gmd_public('essai-annuaire'));
        gmd_save('essai-annuaire', ['published' => true] + $data);
        self::assertTrue(gmd_public('essai-annuaire'));
        gmd_delete_all('essai-annuaire');
        self::assertFileDoesNotExist($shot);
    }
}
