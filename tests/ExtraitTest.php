<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/extrait.php';

final class ExtraitTest extends TestCase
{
    private static function item(string $sous, string $name = 'X', string $materials = ''): array
    {
        return ['ref' => '1', 'nature' => 'livres_medias', 'sous_categorie' => $sous, 'name' => $name, 'materials' => $materials, 'barcode' => ''];
    }

    public function testKindDependsOnTheMedium(): void
    {
        $this->assertSame('lire', extrait_kind(self::item('bd')));
        $this->assertSame('ecouter', extrait_kind(self::item('vinyles')));
        $this->assertSame('ecouter', extrait_kind(self::item('cassettes', 'Album', 'CD audio')));
        $this->assertSame('voir', extrait_kind(self::item('cassettes', 'Le Grand Bleu DVD')));
        $this->assertNull(extrait_kind(self::item('papeterie')));
        $this->assertNull(extrait_kind(['nature' => 'vetements', 'sous_categorie' => 'hauts']));
    }

    public function testSellerLinkIsEmbeddedWhenKnown(): void
    {
        $this->assertSame('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', extrait_embed('https://youtu.be/dQw4w9WgXcQ')['url']);
        $this->assertSame('frame', extrait_embed('https://www.deezer.com/fr/album/302127')['type']);
        $this->assertSame('audio', extrait_embed('https://exemple.fr/a.mp3')['type']);
        $this->assertSame('link', extrait_embed('https://exemple.fr/page')['type']);
        $this->assertSame('link', extrait_embed('https://youtube.com.exemple.fr/watch?v=dQw4w9WgXcQ')['type']);
    }

    public function testAlbumMustMatchTitleAndArtist(): void
    {
        $name = 'Daft Punk — Discovery';
        $this->assertTrue(extrait_album_matches($name, ['artistName' => 'Daft Punk', 'collectionName' => 'Discovery']));
        $this->assertFalse(extrait_album_matches($name, ['artistName' => 'Autre', 'collectionName' => 'Discovery']));
        $this->assertFalse(extrait_album_matches($name, ['artistName' => 'Daft Punk', 'collectionName' => 'Homework']));
    }

    public function testRestrictedPreviewIsNotAnExcerpt(): void
    {
        $url = 'https://archive.org/details/x';
        $this->assertTrue(extrait_ol_readable(['preview' => 'borrow', 'preview_url' => $url]));
        $this->assertFalse(extrait_ol_readable(['preview' => 'restricted', 'preview_url' => $url]));
        $this->assertFalse(extrait_ol_readable(['preview' => 'noview', 'preview_url' => $url]));
    }

    public function testSellerTextComesFirstForBooks(): void
    {
        $book = ['extrait_texte' => "Première ligne.\r\n\r\n\r\nSeconde."] + self::item('livres');
        $this->assertStringContainsString('Lire un extrait', extrait_button_html($book));
        $data = extrait_lookup($book);
        $this->assertSame('text', $data['type']);
        $this->assertSame("Première ligne.\n\nSeconde.", $data['text']);
        $this->assertSame(1500, mb_strlen(extrait_texte_clean(str_repeat('é', 2000))));
    }

    public function testNoButtonForABookWithoutIsbnOrLink(): void
    {
        $this->assertSame('', extrait_button_html(self::item('livres')));
    }
}
