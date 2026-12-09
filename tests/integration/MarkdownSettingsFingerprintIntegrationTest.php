<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\console\controllers\MarkdownController;
use anvildev\beacon\models\Settings;
use anvildev\beacon\models\SitemapSettings;
use anvildev\beacon\Plugin;
use anvildev\beacon\tests\_support\MarkdownEntryFixtures;
use craft\elements\Entry;
use craft\test\TestCase;

/**
 * Issue #90: a stored Markdown row must not keep old content after a setting
 * that shapes the Markdown changes.
 *
 * @group requires-craft
 */
class MarkdownSettingsFingerprintIntegrationTest extends TestCase
{
    use MarkdownEntryFixtures;

    private const STORED = "# Stored row\n";

    /** @var array<string,mixed> */
    private array $savedContentSettings = [];
    /** @var array<string,mixed> */
    private array $savedSiteFrontMatter = [];

    protected function _before(): void
    {
        parent::_before();
        $this->enableGeoMarkdown();
        $settings = Plugin::getInstance()->settings->get();
        foreach (self::contentSettingKeys() as $key) {
            $this->savedContentSettings[$key] = $settings->{$key};
        }
        $this->savedSiteFrontMatter = $this->sitemapSettings()->geoMarkdownFrontMatter;
    }

    protected function _after(): void
    {
        $settings = Plugin::getInstance()->settings->get();
        foreach ($this->savedContentSettings as $key => $value) {
            $settings->{$key} = $value;
        }
        // The cross-request cache is not part of the test transaction: save the original back.
        $this->saveSiteFrontMatter($this->savedSiteFrontMatter);
        $this->restoreGeoMarkdownSettings();
        parent::_after();
    }

    public function testARowBuiltWithTheCurrentSettingsIsServedFromTheStore(): void
    {
        $entry = $this->storedEntry('current');

        $this->assertSame(self::STORED, $this->resolve($entry));
    }

    public function testARowIsRebuiltAfterAContentSettingChanges(): void
    {
        $entry = $this->storedEntry('changed');
        Plugin::getInstance()->settings->get()->geoMarkdownExcerptLength = 5;

        $rebuilt = $this->resolve($entry);

        $this->assertNotSame(self::STORED, $rebuilt, 'the stale row is not served');
        $this->assertSame(Plugin::getInstance()->geoMarkdownExport->exportElement($entry), $rebuilt, 'the row is rebuilt with the current settings');
        $row = $this->storedRow($entry);
        $this->assertSame($rebuilt, $row['markdown'] ?? null, 'the rebuilt Markdown replaces the row');
        $this->assertSame($this->fingerprint($entry), $row['settingsHash'] ?? null);
    }

    public function testARowWithoutAFingerprintIsRebuilt(): void
    {
        $entry = $this->createGuideEntry('legacy');
        // A row from before the migration has no settings hash.
        Plugin::getInstance()->geoMarkdownStore->put((int) $entry->siteId, (int) $entry->id, self::STORED);

        $this->assertNotSame(self::STORED, $this->resolve($entry));
        $this->assertSame($this->fingerprint($entry), $this->storedRow($entry)['settingsHash'] ?? null);
    }

    /**
     * @dataProvider contentChanges
     */
    public function testTheFingerprintChangesWithEachContentSetting(callable $change): void
    {
        $siteId = (int) \Craft::$app->getSites()->getPrimarySite()->id;
        $before = Plugin::getInstance()->geoMarkdownExport->settingsFingerprint($siteId);

        $change(Plugin::getInstance()->settings->get(), $this);

        $this->assertNotSame($before, Plugin::getInstance()->geoMarkdownExport->settingsFingerprint($siteId));
    }

    /**
     * @return array<string,array{callable}>
     */
    public static function contentChanges(): array
    {
        return [
            'full page render' => [static fn(Settings $s) => $s->geoMarkdownFullPageRender = !$s->geoMarkdownFullPageRender],
            'excluded classes' => [static fn(Settings $s) => $s->geoMarkdownExcludedClasses = [...$s->geoMarkdownExcludedClasses, 'beacon-test-class']],
            'body field' => [static fn(Settings $s) => $s->geoMarkdownBodyFieldHandle = 'beaconTestBody'],
            'excerpt length' => [static fn(Settings $s) => $s->geoMarkdownExcerptLength = 123],
            'excerpt fallback' => [static fn(Settings $s) => $s->geoMarkdownExcerptFallbackToDescription = !$s->geoMarkdownExcerptFallbackToDescription],
            'front matter defaults' => [static fn(Settings $s) => $s->geoMarkdownFrontMatterDefaults = ['beaconTest' => 'yes']],
            'entry type defaults' => [static fn(Settings $s) => $s->entryTypeMetaDefaults = ['mdGuides' => ['default' => ['titleField' => 'title']]]],
            'site section front matter' => [static fn(Settings $s, self $t) => $t->saveSiteFrontMatter(['mdGuides' => ['beaconTest' => 'yes']])],
        ];
    }

    public function testTheFingerprintIgnoresSettingsThatDoNotShapeTheMarkdown(): void
    {
        $siteId = (int) \Craft::$app->getSites()->getPrimarySite()->id;
        $before = Plugin::getInstance()->geoMarkdownExport->settingsFingerprint($siteId);

        Plugin::getInstance()->settings->get()->geoMarkdownMdSuffixEnabled = false;

        $this->assertSame($before, Plugin::getInstance()->geoMarkdownExport->settingsFingerprint($siteId));
    }

    public function testSyncGenerateStoresTheFingerprint(): void
    {
        $entry = $this->createGuideEntry('generated');

        $controller = new MarkdownController('markdown', Plugin::getInstance());
        $controller->sync = true;
        $controller->section = 'mdGuides';
        $controller->type = 'entries';
        ob_start();
        $controller->actionGenerate();
        ob_end_clean();

        $this->assertSame($this->fingerprint($entry), $this->storedRow($entry)['settingsHash'] ?? null);
    }

    /**
     * @param array<string, array<string,scalar|null>> $frontMatter
     */
    public function saveSiteFrontMatter(array $frontMatter): void
    {
        $s = $this->sitemapSettings();
        Plugin::getInstance()->siteSettings->saveSitemap(new SitemapSettings(
            $s->siteId, $s->sections, $s->excludeSections, $s->priority, $s->changefreq,
            $s->newsSections, $s->sectionSitemap, $frontMatter,
        ));
    }

    private function sitemapSettings(): SitemapSettings
    {
        return Plugin::getInstance()->siteSettings->getSitemap((int) \Craft::$app->getSites()->getPrimarySite()->id);
    }

    /**
     * @return list<string>
     */
    private static function contentSettingKeys(): array
    {
        return [
            'geoMarkdownFullPageRender', 'geoMarkdownExcludedClasses', 'geoMarkdownBodyFieldHandle',
            'geoMarkdownExcerptLength', 'geoMarkdownExcerptFallbackToDescription',
            'geoMarkdownFrontMatterDefaults', 'entryTypeMetaDefaults',
        ];
    }

    private function storedEntry(string $slug): Entry
    {
        $entry = $this->createGuideEntry($slug);
        Plugin::getInstance()->geoMarkdownExport->storeMarkdown((int) $entry->siteId, (int) $entry->id, self::STORED);
        return $entry;
    }

    private function resolve(Entry $entry): ?string
    {
        return Plugin::getInstance()->geoMarkdownExport->resolveMarkdown($entry);
    }

    private function fingerprint(Entry $entry): string
    {
        return Plugin::getInstance()->geoMarkdownExport->settingsFingerprint((int) $entry->siteId);
    }

    /**
     * @return array<string,mixed>|null
     */
    private function storedRow(Entry $entry): ?array
    {
        return Plugin::getInstance()->geoMarkdownStore->find((int) $entry->siteId, (int) $entry->id);
    }
}
