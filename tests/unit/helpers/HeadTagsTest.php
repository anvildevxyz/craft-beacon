<?php

namespace anvildev\beacon\tests\unit\helpers;

use anvildev\beacon\helpers\HeadTags;
use anvildev\beacon\models\SeoMeta;
use PHPUnit\Framework\TestCase;

/**
 * Direct coverage of the tag-descriptor shape shared by
 * `craft.beacon.headTags()` and the `headTags` GraphQL field.
 */
class HeadTagsTest extends TestCase
{
    public function testTitleReturnsEmptyAttrs(): void
    {
        $tag = HeadTags::title('Hello');

        $this->assertSame(['tag' => 'title', 'attrs' => [], 'content' => 'Hello'], $tag);
    }

    public function testLinkCarriesGivenAttrsAndNullContent(): void
    {
        $tag = HeadTags::link(['rel' => 'canonical', 'href' => 'https://example.test/page']);

        $this->assertSame('link', $tag['tag']);
        $this->assertSame(['rel' => 'canonical', 'href' => 'https://example.test/page'], $tag['attrs']);
        $this->assertNull($tag['content']);
    }

    public function testJsonLdEncodesPayloadAsScriptTag(): void
    {
        $tag = HeadTags::jsonLd(['@context' => 'https://schema.org', '@type' => 'Article']);

        $this->assertSame('script', $tag['tag']);
        $this->assertSame(['type' => 'application/ld+json'], $tag['attrs']);
        $this->assertIsString($tag['content']);
        $decoded = json_decode((string) $tag['content'], true);
        $this->assertSame('Article', $decoded['@type']);
    }

    public function testMetaRowsToTagsConvertsAttrNameContentIntoAttrsMap(): void
    {
        $tags = HeadTags::metaRowsToTags([
            ['attr' => 'name', 'name' => 'description', 'content' => 'A page'],
            ['attr' => 'property', 'name' => 'og:title', 'content' => 'OG Title'],
        ]);

        $this->assertCount(2, $tags);
        $this->assertSame(['tag' => 'meta', 'attrs' => ['name' => 'description', 'content' => 'A page'], 'content' => null], $tags[0]);
        $this->assertSame(['tag' => 'meta', 'attrs' => ['property' => 'og:title', 'content' => 'OG Title'], 'content' => null], $tags[1]);
    }

    public function testMetaRowsToTagsSkipsEmptyContent(): void
    {
        $tags = HeadTags::metaRowsToTags([
            ['attr' => 'name', 'name' => 'robots', 'content' => ''],
            ['attr' => 'name', 'name' => 'description', 'content' => 'A page'],
        ]);

        $this->assertCount(1, $tags);
        $this->assertSame('description', $tags[0]['attrs']['name']);
    }

    public function testMetaTagMapSkipsEmptyScalarsAndKeysByTagName(): void
    {
        $meta = new SeoMeta();
        $meta->description = '';
        $meta->robots = [];
        $meta->openGraph = ['title' => '', 'type' => 'website'];
        $meta->twitter = ['card' => 'summary'];

        $rows = HeadTags::metaTagMap($meta);

        $this->assertArrayNotHasKey('description', $rows);
        $this->assertArrayNotHasKey('robots', $rows);
        $this->assertArrayNotHasKey('og:title', $rows);
        $this->assertSame('summary', $rows['twitter:card']['content']);
    }

    public function testMetaTagMapIncludesArticleTimesOnlyForArticleType(): void
    {
        $meta = new SeoMeta();
        $meta->openGraph = ['type' => 'article'];
        $meta->articleTimes = ['publishedTime' => '2026-01-01T00:00:00Z'];

        $rows = HeadTags::metaTagMap($meta);
        $this->assertSame('2026-01-01T00:00:00Z', $rows['article:published_time']['content']);

        $meta->openGraph = ['type' => 'website'];
        $rowsNotArticle = HeadTags::metaTagMap($meta);
        $this->assertArrayNotHasKey('article:published_time', $rowsNotArticle);
    }

    public function testAiUsageMetaTagRowsEmptyWhenPolicyIsAllow(): void
    {
        $meta = new SeoMeta();
        $meta->aiUsagePolicy = 'allow';

        $this->assertSame([], HeadTags::aiUsageMetaTagRows($meta));
    }

    public function testAiUsageMetaTagRowsIncludesReservationWhenRestrictive(): void
    {
        $meta = new SeoMeta();
        $meta->aiUsagePolicy = 'no-ai';

        $rows = HeadTags::aiUsageMetaTagRows($meta);

        $this->assertNotEmpty($rows);
        $this->assertSame('tdm-reservation', $rows[0]['name']);
        $this->assertSame('name', $rows[0]['attr']);
    }

    public function testAssembleOrdersEveryTagGroupCorrectly(): void
    {
        $meta = new SeoMeta();
        $meta->title = 'Page Title';
        $meta->description = 'A description';
        $meta->canonical = 'https://example.test/page';
        $meta->alternates = [['hreflang' => 'de', 'href' => 'https://example.test/de']];
        $meta->extraMetaTags = [['attr' => 'property', 'name' => 'og:locale:alternate', 'content' => 'de_DE']];
        $meta->aiUsagePolicy = 'no-ai';

        $linksAfterCanonical = [HeadTags::link(['rel' => 'alternate', 'type' => 'text/markdown', 'href' => 'https://example.test/page.md'])];
        $linksAfterAlternates = [HeadTags::link(['rel' => 'next', 'href' => 'https://example.test/page/2'])];

        $tags = HeadTags::assemble(
            $meta,
            HeadTags::metaTagMap($meta),
            $linksAfterCanonical,
            $linksAfterAlternates,
            [['@context' => 'https://schema.org', '@type' => 'Article']],
            ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList'],
        );

        $this->assertSame([
            'title',
            'link:canonical',
            'link:alternate:text/markdown',
            'link:alternate:de',
            'link:next',
            'meta:description',
            'meta:og:locale:alternate',
            'meta:tdm-reservation',
            'script:schema',
            'script:breadcrumb',
        ], array_map($this->tagLabel(...), $tags), 'assemble() must keep this exact tag order so future edits cannot silently reorder it');

        foreach ($tags as $tag) {
            $this->assertArrayHasKey('tag', $tag);
            $this->assertArrayHasKey('attrs', $tag);
            $this->assertArrayHasKey('content', $tag);
            $this->assertIsArray($tag['attrs']);
        }
    }

    public function testAssembleOmitsCanonicalLinkWhenNotSet(): void
    {
        $meta = new SeoMeta();
        $meta->title = 'Untitled';

        $tags = HeadTags::assemble($meta, [], [], [], [], null);

        $this->assertSame(['title'], array_map($this->tagLabel(...), $tags));
    }

    /**
     * @param array{tag:string,attrs:array<string,string>,content:?string} $tag
     */
    private function tagLabel(array $tag): string
    {
        if ($tag['tag'] === 'title') {
            return 'title';
        }
        if ($tag['tag'] === 'link') {
            $attrs = $tag['attrs'];
            return 'link:' . ($attrs['rel'] ?? '?') . (isset($attrs['type']) ? ':' . $attrs['type'] : '') . (isset($attrs['hreflang']) ? ':' . $attrs['hreflang'] : '');
        }
        if ($tag['tag'] === 'meta') {
            return 'meta:' . ($tag['attrs']['name'] ?? $tag['attrs']['property'] ?? '?');
        }
        if ($tag['tag'] === 'script') {
            return 'script:' . (str_contains((string) $tag['content'], 'BreadcrumbList') ? 'breadcrumb' : 'schema');
        }
        return 'unknown:' . $tag['tag'];
    }
}
