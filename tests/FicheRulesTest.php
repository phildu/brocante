<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/fiche-rules.php';

final class FicheRulesTest extends TestCase
{
    #[DataProvider('ranges')]
    public function testPriceFromRange(float $min, float $max, string $expected): void
    {
        $this->assertSame($expected, fiche_price_from_range($min, $max, fiche_rules_defaults()));
    }

    public static function ranges(): array
    {
        return [
            'petit prix : euro inférieur' => [8, 15, '11 €'],
            'moyenne entière' => [8, 14, '11 €'],
            'sous le seuil, décimale' => [5, 10, '7 €'],
            'dès le seuil : 5 € inférieurs' => [25, 40, '30 €'],
            'moyenne ronde' => [25, 45, '35 €'],
            'grand écart' => [50, 80, '65 €'],
            'bornes inversées' => [40, 25, '30 €'],
            'zéro' => [0, 0, '0 €'],
        ];
    }

    public function testCustomThresholdAndSteps(): void
    {
        $rules = fiche_rules_clean(['price_small_step' => 2, 'price_big_from' => 100, 'price_big_step' => 10, 'hide_shooting' => 1, 'scale_optional' => 1]);
        $this->assertSame('14 €', fiche_price_from_range(15, 15, $rules));   // 15 → pas de 2 → 14
        $this->assertSame('110 €', fiche_price_from_range(100, 125, $rules)); // 112,5 → pas de 10 → 110
    }

    public function testCleanClampsAndKeepsDefaults(): void
    {
        $c = fiche_rules_clean(['price_big_step' => -3, 'ambiance_count' => 99, 'packshot_prompt' => '   ']);
        $this->assertSame(1, $c['price_big_step']);
        $this->assertSame(4, $c['ambiance_count']);
        $this->assertSame(FICHE_PACKSHOT_PROMPT, $c['packshot_prompt']);
        $this->assertSame(0, $c['hide_shooting'], 'case décochée = 0');
    }
}
