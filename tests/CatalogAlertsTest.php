<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/catalog-alerts.php';

final class CatalogAlertsTest extends TestCase
{
    public function testDuplicateAndDoubtsBecomeMessages(): void
    {
        $json = "```json\n" . '{"same":[{"ref":"006","raison":"même ceinture"},{"ref":"999"}],"doutes":["Photo floue",""]}' . "\n```";
        $messages = catalog_alerts_parse($json, ['006']);
        $this->assertCount(2, $messages);
        $this->assertStringContainsString('réf. 006', $messages[0]);
        $this->assertSame('Photo floue', $messages[1]);
    }

    public function testUnreadableAnswerRaisesNothing(): void
    {
        $this->assertSame([], catalog_alerts_parse('désolé', ['006']));
    }
}
