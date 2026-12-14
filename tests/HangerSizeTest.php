<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/ambiance-scenes.php';

final class HangerSizeTest extends TestCase
{
    public function testLengthReadFromSizeText(): void
    {
        $this->assertSame(40, ambiance_length_cm('S (probable) · long. env. 40 cm'));
        $this->assertSame(105, ambiance_length_cm('Longueur : 105 cm'));
        $this->assertNull(ambiance_length_cm('M (probable)'));
        $this->assertNull(ambiance_length_cm('long. env. 999 cm'));
    }

    public function testHemZoneDependsOnGarment(): void
    {
        $this->assertSame('mid_thigh', ambiance_hem_zone(['name' => 'Jupe courte', 'size_text' => 'long. env. 40 cm']));
        $this->assertSame('mid_thigh', ambiance_hem_zone(['name' => 'Manteau court', 'size_text' => 'long. env. 85 cm']));
        $this->assertNull(ambiance_hem_zone(['name' => 'Pull', 'size_text' => 'long. env. 60 cm']));
        $this->assertNull(ambiance_hem_zone(['name' => 'Jupe', 'size_text' => 'M']));
    }

    public function testSizeRuleIsMarkedForTheCheck(): void
    {
        $rule = ambiance_size_rule(['name' => 'Jupe', 'size_text' => 'long. env. 40 cm']);
        $this->assertStringContainsString('SIZE CONTROL [mid_thigh]', $rule);
        $this->assertSame('', ambiance_size_rule(['name' => 'Vase', 'size_text' => '20 cm']));
    }

    public function testCheckRejectsOnlyAClearMismatch(): void
    {
        $this->assertTrue(ambiance_hem_ok('x', 'mid_thigh', fn () => 'mid_thigh'));
        $this->assertFalse(ambiance_hem_ok('x', 'mid_thigh', fn () => 'Knee.'));
        $this->assertTrue(ambiance_hem_ok('x', 'mid_thigh', fn () => 'unknown'));
        $this->assertTrue(ambiance_hem_ok('x', 'mid_thigh', fn () => null));
    }

    public function testDumbbellsStayIndoorsInAGym(): void
    {
        $gym = AMBIANCE_SPORT_SETTINGS['fitness'];
        $this->assertSame($gym, ambiance_settings('sport', ['name' => 'Haltère à disques', 'sous_categorie' => '']));
        $this->assertSame($gym, ambiance_settings('sport', ['name' => 'Banc', 'sous_categorie' => 'fitness']));
        $this->assertSame(AMBIANCE_HOME_SETTINGS['sport'], ambiance_settings('sport', ['name' => 'Objet']));
    }

    public function testLingerieGoesOnADressFormNeverOnAPerson(): void
    {
        if (!function_exists('category_label')) require_once __DIR__ . '/../includes/functions.php';
        $scene = ambiance_scene(['name' => 'Nuisette', 'nature' => 'vetements', 'sous_categorie' => 'lingerie']);
        $this->assertFalse($scene['person']);
        $this->assertStringContainsString('dress form', $scene['en']);
    }

    public function testCutoutRemovesTheHanger(): void
    {
        require_once __DIR__ . '/../includes/functions.php';
        $this->assertStringContainsString('remove the hanger', build_detoure_fallback_prompt());
        $this->assertStringContainsString('sleeves', build_detoure_fallback_prompt());
        $this->assertStringContainsString('never erase stains', build_detoure_fallback_prompt());
    }

    public function testDimensionsGoWithEveryScene(): void
    {
        require_once __DIR__ . '/../includes/functions.php';
        foreach ([['name' => 'Haltère', 'nature' => 'sport'], ['name' => 'Nuisette', 'nature' => 'vetements', 'sous_categorie' => 'lingerie'], ['name' => 'Truc']] as $product) {
            $this->assertStringContainsString('long. env. 36 cm', ambiance_scene($product + ['size_text' => 'long. env. 36 cm'])['en']);
            $this->assertStringNotContainsString('REAL SIZE', ambiance_scene($product)['en']);
        }
    }
}
