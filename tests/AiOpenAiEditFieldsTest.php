<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/ai-providers.php';

/** Formulaire envoyé à un service d'images « compatible OpenAI » (OpenAI, Meta Muse Image). */
final class AiOpenAiEditFieldsTest extends TestCase
{
    public function testMetaRecoitLeFormatDemandeDuPngEtToutesLesImages(): void
    {
        $f = ai_provider_openai_edit_fields(['base_url' => 'https://api.meta.ai/v1'], 'muse-image-1.0', 'Détoure', '4:5', ['a', 'b']);
        self::assertSame('1232x1536', $f['size']);
        self::assertSame('png', $f['output_format']);
        self::assertSame(['a', 'b'], [$f['image[0]'], $f['image[1]']]);
        self::assertArrayNotHasKey('image', $f);
    }

    public function testMetaSansFormatLaisseLaTailleAuService(): void
    {
        $f = ai_provider_openai_edit_fields(['base_url' => 'https://api.meta.ai/v1'], 'muse-image-1.0', 'Détoure', null, ['a']);
        self::assertArrayNotHasKey('size', $f);
        self::assertSame('a', $f['image']);
    }

    public function testLesAutresServicesGardentLesTaillesOpenAi(): void
    {
        $f = ai_provider_openai_edit_fields(['base_url' => 'https://api.openai.com/v1'], 'gpt-image-1', 'Détoure', '4:5', ['a']);
        self::assertSame('1024x1024', $f['size']);
        self::assertArrayNotHasKey('output_format', $f);
    }
}
