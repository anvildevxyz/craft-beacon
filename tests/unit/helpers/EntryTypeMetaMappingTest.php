<?php

namespace anvildev\beacon\tests\unit\helpers;

use anvildev\beacon\helpers\EntryTypeMetaMapping;
use craft\fields\Assets;
use craft\fields\Lightswitch;
use craft\fields\PlainText;
use PHPUnit\Framework\TestCase;

/**
 * Pure logic of the entry-type meta mapping tier (issue #61).
 */
class EntryTypeMetaMappingTest extends TestCase
{
    public function testNormalizeRowKeepsAllowedValuesAndTrims(): void
    {
        $row = EntryTypeMetaMapping::normalizeRow([
            'titleField' => ' seoHeadline ',
            'descriptionField' => 'summary',
            'imageField' => 'heroImage',
            'ogType' => 'article',
            'twitterCard' => 'summary_large_image',
        ]);

        $this->assertSame([
            'titleField' => 'seoHeadline',
            'descriptionField' => 'summary',
            'imageField' => 'heroImage',
            'ogType' => 'article',
            'twitterCard' => 'summary_large_image',
        ], $row);
    }

    public function testNormalizeRowDropsUnknownKeysBlanksAndValuesOutsideTheAllowedSets(): void
    {
        $row = EntryTypeMetaMapping::normalizeRow([
            'titleField' => '',
            'descriptionField' => ['not', 'a', 'string'],
            'ogType' => 'video.movie',
            'twitterCard' => 'player',
            'robots' => 'noindex',
            'imageField' => 'heroImage',
        ]);

        $this->assertSame(['imageField' => 'heroImage'], $row);
    }

    public function testNormalizeRowReturnsNullWhenNothingIsLeft(): void
    {
        $this->assertNull(EntryTypeMetaMapping::normalizeRow(['titleField' => '', 'ogType' => '']));
        $this->assertNull(EntryTypeMetaMapping::normalizeRow([]));
    }

    public function testRowForReturnsTheRowOfTheSectionAndEntryTypePairOnly(): void
    {
        $map = [
            'recipes' => [
                'recipe' => ['descriptionField' => 'summary'],
                'collection' => ['ogType' => 'website'],
            ],
            'news' => ['article' => ['ogType' => 'article']],
        ];

        $this->assertSame(['descriptionField' => 'summary'], EntryTypeMetaMapping::rowFor($map, 'recipes', 'recipe'));
        $this->assertSame(['ogType' => 'website'], EntryTypeMetaMapping::rowFor($map, 'recipes', 'collection'));
        $this->assertSame([], EntryTypeMetaMapping::rowFor($map, 'news', 'recipe'), 'same type handle in another section must not match');
        $this->assertSame([], EntryTypeMetaMapping::rowFor($map, 'pages', 'page'));
        $this->assertSame([], EntryTypeMetaMapping::rowFor($map, null, 'recipe'));
        $this->assertSame([], EntryTypeMetaMapping::rowFor($map, 'recipes', ''));
        $this->assertSame([], EntryTypeMetaMapping::rowFor('not-an-array', 'recipes', 'recipe'));
    }

    public function testToPlainTextStripsHtmlDecodesEntitiesAndCollapsesWhitespace(): void
    {
        $this->assertSame(
            'First paragraph. Second & last paragraph.',
            EntryTypeMetaMapping::toPlainText("<p>First <strong>paragraph</strong>.</p>\n<p>Second &amp; last&nbsp;paragraph.</p>"),
        );
        $this->assertSame('Line one Line two', EntryTypeMetaMapping::toPlainText('Line one<br>Line two'));
    }

    public function testToPlainTextAcceptsStringableValues(): void
    {
        $value = new class() implements \Stringable {
            public function __toString(): string
            {
                return '<p>From CKEditor</p>';
            }
        };

        $this->assertSame('From CKEditor', EntryTypeMetaMapping::toPlainText($value));
    }

    public function testToPlainTextReturnsNullForEmptyAndNonTextValues(): void
    {
        $this->assertNull(EntryTypeMetaMapping::toPlainText(null));
        $this->assertNull(EntryTypeMetaMapping::toPlainText(''));
        $this->assertNull(EntryTypeMetaMapping::toPlainText('<p> &nbsp; </p>'));
        $this->assertNull(EntryTypeMetaMapping::toPlainText(['array']));
    }

    public function testTruncateKeepsShortTextAndCutsLongTextAtAWordBoundary(): void
    {
        $this->assertSame('Short text.', EntryTypeMetaMapping::truncate('Short text.', 160));

        $long = str_repeat('word ', 50);
        $cut = EntryTypeMetaMapping::truncate(trim($long), 160);

        $this->assertLessThanOrEqual(160, mb_strlen($cut));
        $this->assertStringEndsWith('word…', $cut);
    }

    public function testTruncateCutsMidWordWhenThereIsNoUsefulBoundary(): void
    {
        $cut = EntryTypeMetaMapping::truncate(str_repeat('x', 300), 160);

        $this->assertSame(160, mb_strlen($cut));
        $this->assertStringEndsWith('…', $cut);
    }

    public function testFieldTypeRules(): void
    {
        $this->assertTrue(EntryTypeMetaMapping::isTextField(new PlainText()));
        $this->assertFalse(EntryTypeMetaMapping::isTextField(new Assets()));
        $this->assertFalse(EntryTypeMetaMapping::isTextField(new Lightswitch()));

        $this->assertTrue(EntryTypeMetaMapping::isImageField(new Assets()));
        $this->assertFalse(EntryTypeMetaMapping::isImageField(new PlainText()));
    }

    public function testNoneHasEveryKeySetToNull(): void
    {
        $this->assertSame(
            ['title' => null, 'description' => null, 'imageAssetId' => null, 'ogType' => null, 'twitterCard' => null],
            EntryTypeMetaMapping::none(),
        );
    }
}
