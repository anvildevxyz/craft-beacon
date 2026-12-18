<?php

namespace anvildev\beacon\tests\unit\services;

use anvildev\beacon\helpers\EntryTypeMetaMapping;
use anvildev\beacon\services\MetaResolverService;
use craft\elements\Asset;
use craft\elements\Entry;
use PHPUnit\Framework\TestCase;

/**
 * Resolution order with the entry-type mapping tier (issue #61):
 * per-entry override → entry-type mapping → templates (section/global).
 *
 * The mapped values are injected through a test subclass, so these tests
 * cover the precedence rules without a Craft entry. The integration test
 * {@see \anvildev\beacon\tests\integration\EntryTypeMetaMappingIntegrationTest}
 * covers reading real fields.
 */
class MetaResolverEntryTypeTierTest extends TestCase
{
    private const GEO_DEFAULTS = [
        'titleTemplate' => '{title} | {siteName}',
        'descriptionTemplate' => 'About {title}.',
    ];

    public function testWithoutAMappingTheTemplatesApplyUnchanged(): void
    {
        $meta = $this->resolver([])->resolve([], 'Lasagne', 'My Site', self::GEO_DEFAULTS);

        $this->assertSame('Lasagne | My Site', $meta->title);
        $this->assertSame('About Lasagne.', $meta->description);
        $this->assertSame('global', $meta->sourceMap['title']);
        $this->assertSame('global', $meta->sourceMap['description']);
        $this->assertSame('website', ($meta->openGraph['type'] ?? null));
        $this->assertSame('summary', ($meta->twitter['card'] ?? null));
    }

    public function testMappedTitleReplacesTheTitleTokenInsideTheTemplate(): void
    {
        $meta = $this->resolver(['title' => 'Best Lasagne Ever'])->resolve([], 'Lasagne', 'My Site', self::GEO_DEFAULTS);

        $this->assertSame('Best Lasagne Ever | My Site', $meta->title);
        $this->assertSame('entryType', $meta->sourceMap['title']);
        $this->assertSame('Best Lasagne Ever | My Site', ($meta->openGraph['title'] ?? null));
        $this->assertSame('About Lasagne.', $meta->description, 'the description template keeps the entry title');
    }

    public function testMappedDescriptionBeatsTheDescriptionTemplate(): void
    {
        $meta = $this->resolver(['description' => 'Layers of pasta and sauce.'])
            ->resolve([], 'Lasagne', 'My Site', self::GEO_DEFAULTS);

        $this->assertSame('Layers of pasta and sauce.', $meta->description);
        $this->assertSame('entryType', $meta->sourceMap['description']);
        $this->assertSame('Layers of pasta and sauce.', ($meta->openGraph['description'] ?? null));
        $this->assertSame('Layers of pasta and sauce.', ($meta->twitter['description'] ?? null));
    }

    public function testPerEntryOverrideBeatsTheMapping(): void
    {
        $meta = $this->resolver(['title' => 'Mapped title', 'description' => 'Mapped description.'])->resolve(
            ['title' => 'Editor title', 'description' => 'Editor description.'],
            'Lasagne',
            'My Site',
            self::GEO_DEFAULTS,
        );

        $this->assertSame('Editor title', $meta->title);
        $this->assertSame('Editor description.', $meta->description);
        $this->assertSame('entry', $meta->sourceMap['title']);
        $this->assertSame('entry', $meta->sourceMap['description']);
    }

    public function testEmptyMappedFieldsFallThroughToTheTemplates(): void
    {
        // readValues() gives null for an empty or missing mapped field.
        $meta = $this->resolver(['title' => null, 'description' => null])
            ->resolve([], 'Lasagne', 'My Site', self::GEO_DEFAULTS);

        $this->assertSame('Lasagne | My Site', $meta->title);
        $this->assertSame('About Lasagne.', $meta->description);
        $this->assertSame('global', $meta->sourceMap['title']);
    }

    public function testMappedOgTypeBeatsTheAutomaticTypeAndTheEntryOverrideBeatsBoth(): void
    {
        $mapped = $this->resolver(['ogType' => 'article'])->resolve([], 'Lasagne', 'My Site', self::GEO_DEFAULTS);
        $this->assertSame('article', ($mapped->openGraph['type'] ?? null));

        $profile = $this->resolver(['ogType' => 'profile'])
            ->resolve([], 'Lasagne', 'My Site', self::GEO_DEFAULTS, null, null, ['Article']);
        $this->assertSame('profile', ($profile->openGraph['type'] ?? null), 'the mapping beats the schema-bundle Article auto type');

        $override = $this->resolver(['ogType' => 'article'])
            ->resolve(['openGraph' => ['type' => 'book']], 'Lasagne', 'My Site', self::GEO_DEFAULTS);
        $this->assertSame('book', ($override->openGraph['type'] ?? null));
    }

    public function testMappedTwitterCardBeatsTheAutomaticCardAndTheEntryOverrideBeatsBoth(): void
    {
        $mapped = $this->resolver(['twitterCard' => 'summary_large_image'])
            ->resolve([], 'Lasagne', 'My Site', self::GEO_DEFAULTS);
        $this->assertSame('summary_large_image', ($mapped->twitter['card'] ?? null));

        $override = $this->resolver(['twitterCard' => 'summary_large_image'])
            ->resolve(['twitter' => ['card' => 'summary']], 'Lasagne', 'My Site', self::GEO_DEFAULTS);
        $this->assertSame('summary', ($override->twitter['card'] ?? null));
    }

    public function testMappedImageIsIgnoredWhenTheEntryHasADirectImageUrl(): void
    {
        $meta = $this->resolver(['image' => $this->createMock(Asset::class)])
            ->resolve(['ogImage' => 'https://example.test/editor.jpg'], 'Lasagne', 'My Site', self::GEO_DEFAULTS);

        $this->assertSame('https://example.test/editor.jpg', ($meta->openGraph['image'] ?? null));
    }

    public function testMappedTitleIsIgnoredWhenTheTemplateHasNoTitleToken(): void
    {
        $meta = $this->resolver(['title' => 'Best Lasagne Ever'])
            ->resolve([], 'Lasagne', 'My Site', ['titleTemplate' => '{siteName} – News'] + self::GEO_DEFAULTS);

        $this->assertSame('My Site – News', $meta->title);
        $this->assertSame('global', $meta->sourceMap['title']);
    }

    public function testFieldsTheEntryOverridesAreNotRead(): void
    {
        $resolver = new class() extends MetaResolverService {
            /** @var list<string>|null */
            public ?array $lastSkip = null;

            protected function entryTypeMappedValues(array $geoDefaults, ?Entry $entry, array $skip): array
            {
                $this->lastSkip = $skip;
                return EntryTypeMetaMapping::none();
            }
        };

        $resolver->resolve(
            ['title' => 'Editor title', 'description' => 'Editor description.', 'ogImage' => 'https://example.test/a.jpg'],
            'Lasagne',
            'My Site',
            self::GEO_DEFAULTS,
        );
        $this->assertSame(['title', 'description', 'image'], $resolver->lastSkip);

        $resolver->resolve(['openGraph' => ['image' => 'https://example.test/a.jpg']], 'Lasagne', 'My Site', self::GEO_DEFAULTS);
        $this->assertSame(['image'], $resolver->lastSkip);

        $resolver->resolve(['description' => '   '], 'Lasagne', 'My Site', self::GEO_DEFAULTS);
        $this->assertSame([], $resolver->lastSkip, 'a blank description is not an override');
    }

    /**
     * @param array<string,mixed> $values Partial mapped values; missing keys are null.
     */
    private function resolver(array $values): MetaResolverService
    {
        $mapped = array_merge(EntryTypeMetaMapping::none(), $values);

        return new class($mapped) extends MetaResolverService {
            /**
             * @param array<string,mixed> $mapped
             */
            public function __construct(private array $mapped)
            {
                parent::__construct();
            }

            protected function entryTypeMappedValues(array $geoDefaults, ?Entry $entry, array $skip): array
            {
                /** @phpstan-ignore-next-line return.type */
                return $this->mapped;
            }
        };
    }
}
