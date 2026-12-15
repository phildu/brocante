<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/ai-providers.php';
require_once __DIR__ . '/../includes/ai-usage.php';

/** Plafond mensuel dur d'IA : coupe-circuit en euros, par plateforme avec exception par boutique. */
final class AiMonthlyCapTest extends TestCase
{
    public function testPasDePlafondParDefaut(): void
    {
        self::assertNull(ai_monthly_cap_resolve([], 'chalet'));
        self::assertNull(ai_monthly_cap_resolve(['monthly_cap_eur' => 0], 'chalet'));
        self::assertNull(ai_monthly_cap_resolve(['monthly_cap_eur' => ''], 'chalet'));
        self::assertNull(ai_monthly_cap_resolve(['monthly_cap_eur' => 'abc'], 'chalet'));
    }

    public function testLePlafondDeLaPlateformeVautPourToutesLesBoutiques(): void
    {
        self::assertSame(10.0, ai_monthly_cap_resolve(['monthly_cap_eur' => 10], 'chalet'));
        self::assertSame(2.5, ai_monthly_cap_resolve(['monthly_cap_eur' => '2.5'], ''));
    }

    public function testUneBoutiqueAUneExceptionOuPasDePlafond(): void
    {
        $settings = ['monthly_cap_eur' => 10, 'shop_caps' => ['chalet' => 25, 'naty' => 0]];
        self::assertSame(25.0, ai_monthly_cap_resolve($settings, 'chalet'));
        self::assertNull(ai_monthly_cap_resolve($settings, 'naty'), '0 = aucun plafond pour cette boutique');
        self::assertSame(10.0, ai_monthly_cap_resolve($settings, 'autre'));
    }

    public function testBloqueDesQueLaDepenseAtteintLePlafond(): void
    {
        $sous = ai_cap_evaluate(10.0, 9.99);
        self::assertFalse($sous['blocked']);
        self::assertEqualsWithDelta(0.01, $sous['left'], 0.0001);
        self::assertTrue(ai_cap_evaluate(10.0, 10.0)['blocked']);
        $au_dessus = ai_cap_evaluate(10.0, 176.73);
        self::assertTrue($au_dessus['blocked']);
        self::assertSame(0.0, $au_dessus['left']);
    }
}
