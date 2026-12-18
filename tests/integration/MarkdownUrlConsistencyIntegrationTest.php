<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\models\SeoMeta;
use anvildev\beacon\Plugin;
use anvildev\beacon\tests\_support\MarkdownEntryFixtures;
use anvildev\beacon\variables\BeaconVariable;
use Craft;
use craft\elements\Entry;
use craft\helpers\UrlHelper;
use craft\test\TestCase;
use ReflectionMethod;

/**
 * The `<link rel="alternate" type="text/markdown">` tag, the GEO provenance
 * citations and the "GEO Markdown" preview target advertise only a Markdown
 * export that Beacon serves, with the URL of `markdownUrl()` (#86).
 *
 * @group requires-craft
 */
class MarkdownUrlConsistencyIntegrationTest extends TestCase
{
    use MarkdownEntryFixtures;

    protected function _before(): void
    {
        parent::_before();
        $this->enableGeoMarkdown();
        Plugin::getInstance()->settings->get()->geoProvenanceSchemaEnabled = true;
    }

    protected function _after(): void
    {
        $this->restoreGeoMarkdownSettings();
        parent::_after();
    }

    public function testAllThreeUseTheMarkdownUrlOfAnExportableEntry(): void
    {
        $entry = $this->createGuideEntry('exportable');
        // The test site has no pretty URLs: before #86 the alternate was `index.php.md?p=…`.
        $expected = UrlHelper::siteUrl('guides/exportable.md');

        $this->assertSame($expected, $this->alternateFor($entry));
        $this->assertContains($expected, $this->citationsFor($entry));
        $this->assertSame([$expected], $this->previewUrlsFor($entry));
    }

    public function testNothingAdvertisesAnEntryOutsideTheSectionAllowlist(): void
    {
        $entry = $this->createGuideEntry('outside-allowlist');
        Plugin::getInstance()->settings->get()->geoMarkdownSectionAllowlist = ['someOtherSection'];

        $this->assertNull(Plugin::getInstance()->geoMarkdownExport->exportElement($entry), 'the export gives a 404');
        $this->assertNothingAdvertised($entry);
    }

    public function testNothingAdvertisesAnEntryWithTheExcludeOverride(): void
    {
        $this->assertNothingAdvertised($this->createGuideEntry('excluded', ['aiMarkdown' => ['enabled' => 'exclude']]));
    }

    public function testNothingAdvertisesAnyExportWhenGeoMarkdownIsOff(): void
    {
        $entry = $this->createGuideEntry('geo-off');
        Plugin::getInstance()->settings->get()->geoMarkdownEnabled = false;

        $this->assertNothingAdvertised($entry);
    }

    public function testAlternateUsesGeoExportWhenTheSuffixIsOff(): void
    {
        $entry = $this->createGuideEntry('suffix-off');
        Plugin::getInstance()->settings->get()->geoMarkdownMdSuffixEnabled = false;

        $alternate = (string) $this->alternateFor($entry);
        $this->assertStringContainsString('geo/export', $alternate);
        $this->assertStringContainsString('id=' . $entry->id, $alternate);
    }

    public function testAlternateFollowsTheUriAndNotTheCanonicalOverride(): void
    {
        $entry = $this->createGuideEntry('with-canonical', ['canonical' => 'https://elsewhere.example.com/page']);

        $this->assertSame(UrlHelper::siteUrl('guides/with-canonical.md'), $this->alternateFor($entry));
    }

    public function testNoindexFromTheResolvedMetaStillHidesTheAlternate(): void
    {
        $entry = $this->createGuideEntry('meta-noindex');
        $meta = new SeoMeta();
        $meta->robots = ['noindex'];

        $this->assertNull($this->alternateFor($entry, $meta));
    }

    public function testADraftPreviewsTheExportOfItsLiveEntry(): void
    {
        $entry = $this->createGuideEntry('with-draft');
        $draft = Craft::$app->getDrafts()->createDraft($entry, Craft::$app->getUsers()->getUserById(1)?->id);

        $this->assertSame([UrlHelper::siteUrl('guides/with-draft.md')], $this->previewUrlsFor($draft));
    }

    public function testInLivePreviewADraftGetsTheUrlOfItsLiveEntryEverywhere(): void
    {
        $entry = $this->createGuideEntry('previewed');
        $draft = Craft::$app->getDrafts()->createDraft($entry, Craft::$app->getUsers()->getUserById(1)?->id);
        $expected = UrlHelper::siteUrl('guides/previewed.md');
        // Craft's PreviewController sets this before it matches the draft by its URI.
        $draft->previewing = true;

        $this->assertSame($expected, $this->alternateFor($draft));
        $this->assertContains($expected, $this->citationsFor($draft));
        $this->assertSame('https://claude.ai/new?q=' . rawurlencode("Read {$expected} and summarize it."), (new BeaconVariable())->claudeUrl($draft));
    }

    public function testADisabledEntryGetsNoPreviewTarget(): void
    {
        $this->assertSame([], $this->previewUrlsFor($this->createGuideEntry('disabled', enabled: false)));
    }

    private function assertNothingAdvertised(Entry $entry): void
    {
        $this->assertNull($this->alternateFor($entry), 'alternate link');
        foreach ($this->citationsFor($entry) as $citation) {
            $this->assertStringNotContainsString('.md', $citation, 'citation');
            $this->assertStringNotContainsString('geo/export', $citation, 'citation');
        }
        $this->assertSame([], $this->previewUrlsFor($entry), 'preview target');
    }

    private function alternateFor(Entry $entry, ?SeoMeta $meta = null): ?string
    {
        Craft::$app->getUrlManager()->setMatchedElement($entry);
        $variable = new BeaconVariable();

        return (new ReflectionMethod($variable, 'resolveMarkdownAlternateUrl'))->invoke($variable, $meta ?? new SeoMeta());
    }

    /**
     * @return list<string>
     */
    private function citationsFor(Entry $entry): array
    {
        $variable = new BeaconVariable();
        $node = (new ReflectionMethod($variable, 'buildGeoProvenanceSchemaNode'))->invoke($variable, $entry);
        $this->assertIsArray($node, 'the provenance node is on');

        return $node['citation'];
    }

    /**
     * @return list<string>
     */
    private function previewUrlsFor(Entry $entry): array
    {
        $label = Craft::t('beacon', 'plugin.geo.markdown');
        $targets = array_filter($entry->getPreviewTargets(), static fn(array $target): bool => $target['label'] === $label);

        return array_values(array_map(static fn(array $target): string => (string) $target['url'], $targets));
    }
}
