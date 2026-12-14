<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/mcp.php';

/** Envoi de photos du MCP : contrôles des fichiers et des nouveaux champs de fiche (sans base). */
final class McpUploadTest extends TestCase
{
    public function testRealImageIsAccepted(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'mcp');
        imagejpeg(imagecreatetruecolor(20, 30), $file);
        mcp_upload_check_image($file);
        unlink($file);
        $this->addToAssertionCount(1);
    }

    public function testNonImageIsRefused(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'mcp');
        file_put_contents($file, '<?php echo 1;');
        try {
            mcp_upload_check_image($file);
            self::fail('Un script ne doit pas passer.');
        } catch (McpToolError $e) {
            self::assertStringContainsString('Format', $e->getMessage());
        } finally {
            unlink($file);
        }
    }

    public function testNatureSubCategoryAndEstimates(): void
    {
        $out = mcp_product_clean(['nature' => 'vetements', 'sous_categorie' => 'pantalons', 'est_min' => '8', 'est_max' => '14,5']);
        self::assertSame('pantalons', $out['sous_categorie']);
        self::assertSame(14.5, $out['est_max']);
        $this->expectException(McpToolError::class);
        mcp_product_clean(['sous_categorie' => 'inconnue'], ['nature' => 'vetements']);
    }
}
