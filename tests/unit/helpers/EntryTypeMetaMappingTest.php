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

    public function testNormalizeMapCleansEveryRowAndDropsEmptyOnes(): void
    {
        $map = EntryTypeMetaMapping::normalizeMap([
            'recipes' => [
                'recipe' => ['descriptionField' => ' summary ', 'ogType' => 'video.movie'],
                'collection' => ['ogType' => ''],
            ],
            'news' => 'not-an-array',
            7 => ['x' => ['ogType' => 'article']],
        ]);

        $this->assertSame(['recipes' => ['recipe' => ['descriptionField' => 'summary']]], $map);
    }

    public function testNormalizeMapAppliesTheRowFilter(): void
    {
        $seen = [];
        $map = EntryTypeMetaMapping::normalizeMap(
            [
                'recipes' => [
                    'recipe' => ['titleField' => 'unknownField', 'ogType' => 'article'],
                    'gone' => ['ogType' => 'article'],
                ],
            ],
            static function(string $section, string $type, array $row) use (&$seen): ?array {
                $seen[] = "$section/$type";
                if ($type === 'gone') {
                    return null;
                }
                unset($row['titleField']);
                return $row;
            },
        );

        $this->assertSame(['recipes/recipe', 'recipes/gone'], $seen);
        $this->assertSame(['recipes' => ['recipe' => ['ogType' => 'article']]], $map);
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

    public function testFieldTypeRules(): void
    {
        $plainText = $this->field(PlainText::class);
        $assets = $this->field(Assets::class);

        $this->assertTrue(EntryTypeMetaMapping::isTextField($plainText));
        $this->assertFalse(EntryTypeMetaMapping::isTextField($assets));
        $this->assertFalse(EntryTypeMetaMapping::isTextField($this->field(Lightswitch::class)));

        $this->assertTrue(EntryTypeMetaMapping::isImageField($assets));
        $this->assertFalse(EntryTypeMetaMapping::isImageField($plainText));
    }

    /**
     * The rules only check the field class. Skip the constructor: on Craft 6
     * the Assets field builds a condition there, which needs a booted app.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function field(string $class): object
    {
        return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    }
}
