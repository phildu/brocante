<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Les scripts de assets/ sont servis tels quels : contrairement aux pages, leurs adresses ne sont pas
 * préfixées pour un commerce sous /<slug>/. Un « /admin/… » ou « /page.php » écrit en dur part alors à la
 * racine, sans la session du commerce (« Session expirée »). Il faut le préfixer par APP_BASE.
 */
final class AssetBasePathTest extends TestCase
{
    public function testScriptsPrefixentLeursAdresses(): void
    {
        $fautes = [];
        foreach (glob(dirname(__DIR__) . '/assets/*.js') ?: [] as $file) {
            foreach (file($file) ?: [] as $i => $line) {
                $nue = preg_match('~(?<!\+ )(?<!\+)([\'"`])/(admin/|oauth/|[a-z0-9-]+\.php)~i', $line);
                if ($nue) {
                    $fautes[] = basename($file) . ':' . ($i + 1) . ' ' . trim($line);
                }
            }
        }
        self::assertSame([], $fautes);
    }
}
