<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\console\controllers\MarkdownController;
use anvildev\beacon\models\Settings;
use anvildev\beacon\models\SitemapSettings;
use anvildev\beacon\Plugin;
use anvildev\beacon\tests\_support\MarkdownEntryFixtures;
use Craft;
use craft\elements\Entry;
use craft\test\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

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

    private Settings $savedSettings;
    private SitemapSettings $savedSitemap;

    protected function _before(): void
    {
        parent::_before();
        $this->savedSettings = clone Plugin::getInstance()->settings->get();
        $this->savedSitemap = $this->sitemapSettings();
        $this->enableGeoMarkdown();
    }

    protected function _after(): void
    {
        $this->setColumnFlag(null);
        $this->restoreGeoMarkdownSettings();
        $settings = Plugin::getInstance()->settings->get();
        foreach (get_object_vars($this->savedSettings) as $key => $value) {
            $settings->{$key} = $value;
        }
        // The cross-request cache is not part of the test transaction: save the original back.
        Plugin::getInstance()->siteSettings->saveSitemap($this->savedSitemap);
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
        $this->assertSame($this->fingerprint(), $row['settingsHash'] ?? null);
    }

    public function testARowWithoutAFingerprintIsRebuilt(): void
    {
        $entry = $this->storedEntry('legacy');
        // A row from before the migration has no settings hash.
        Craft::$app->getDb()->createCommand()
            ->update('{{%beacon_geo_markdown}}', ['settingsHash' => null], ['elementId' => (int) $entry->id])
            ->execute();

        $this->assertNotSame(self::STORED, $this->resolve($entry));
        $this->assertSame($this->fingerprint(), $this->storedRow($entry)['settingsHash'] ?? null);
    }

    public function testBeforeTheMigrationTheStoreWorksWithoutTheColumn(): void
    {
        // After a deploy and before `craft up`, the column does not exist yet.
        $this->setColumnFlag(false);
        $entry = $this->storedEntry('before-migration');

        $row = $this->storedRow($entry);
        $this->assertNotNull($row, 'the store writes without the column');
        $this->assertNull($row['settingsHash'], 'the store does not read the column');
        Plugin::getInstance()->settings->get()->geoMarkdownExcerptLength = 5;
        $this->assertSame(self::STORED, $this->resolve($entry), 'without the column, the row is served as before');
    }

    #[DataProvider('contentSettingChanges')]
    public function testTheFingerprintChangesWithEachContentSetting(string $key, mixed $value): void
    {
        $before = $this->fingerprint();

        Plugin::getInstance()->settings->get()->{$key} = $value;

        $this->assertNotSame($before, $this->fingerprint());
    }

    /**
     * @return array<string,array{string,mixed}>
     */
    public static function contentSettingChanges(): array
    {
        return [
            'full page render' => ['geoMarkdownFullPageRender', false],
            'excluded classes' => ['geoMarkdownExcludedClasses', ['beacon-test-class']],
            'body field' => ['geoMarkdownBodyFieldHandle', 'beaconTestBody'],
            'excerpt length' => ['geoMarkdownExcerptLength', 123],
            'excerpt fallback' => ['geoMarkdownExcerptFallbackToDescription', false],
            'front matter defaults' => ['geoMarkdownFrontMatterDefaults', ['beaconTest' => 'yes']],
            'entry type defaults' => ['entryTypeMetaDefaults', ['mdGuides' => ['default' => ['titleField' => 'title']]]],
        ];
    }

    public function testTheFingerprintChangesWithTheSectionFrontMatterOfTheSite(): void
    {
        $before = $this->fingerprint();
        $current = $this->sitemapSettings();

        Plugin::getInstance()->siteSettings->saveSitemap(new SitemapSettings(
            siteId: $current->siteId,
            sections: $current->sections,
            excludeSections: $current->excludeSections,
            priority: $current->priority,
            changefreq: $current->changefreq,
            newsSections: $current->newsSections,
            sectionSitemap: $current->sectionSitemap,
            geoMarkdownFrontMatter: ['mdGuides' => ['beaconTest' => 'yes']],
        ));

        $this->assertNotSame($before, $this->fingerprint());
    }

    /**
     * Guards the input list of the fingerprint: a new `geoMarkdown*` setting must be
     * sorted into the content settings (with a case above) or the other settings.
     */
    public function testEachGeoMarkdownSettingIsSortedIntoTheFingerprintOrNot(): void
    {
        $content = array_column(self::contentSettingChanges(), 0);
        $notContent = [
            'geoMarkdownEnabled', 'geoMarkdownMdSuffixEnabled', 'geoMarkdownSectionAllowlist',
            'geoMarkdownAutoServeBots', 'geoMarkdownNegotiateAcceptHeader',
        ];
        $all = array_values(array_filter(
            array_keys(get_object_vars(new Settings())),
            static fn(string $key): bool => str_starts_with($key, 'geoMarkdown'),
        ));

        $this->assertEqualsCanonicalizing($all, array_values(array_filter(
            [...$content, ...$notContent],
            static fn(string $key): bool => str_starts_with($key, 'geoMarkdown'),
        )));
    }

    public function testTheFingerprintIgnoresSettingsThatDoNotShapeTheMarkdown(): void
    {
        $before = $this->fingerprint();

        Plugin::getInstance()->settings->get()->geoMarkdownMdSuffixEnabled = false;

        $this->assertSame($before, $this->fingerprint());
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

        $this->assertSame($this->fingerprint(), $this->storedRow($entry)['settingsHash'] ?? null);
    }

    private function setColumnFlag(?bool $hasColumn): void
    {
        (new \ReflectionProperty(Plugin::getInstance()->geoMarkdownStore, 'hasSettingsHash'))
            ->setValue(Plugin::getInstance()->geoMarkdownStore, $hasColumn);
    }

    private function storedEntry(string $slug): Entry
    {
        $entry = $this->createGuideEntry($slug);
        Plugin::getInstance()->geoMarkdownStore->put((int) $entry->siteId, (int) $entry->id, self::STORED);
        return $entry;
    }

    private function resolve(Entry $entry): ?string
    {
        return Plugin::getInstance()->geoMarkdownExport->resolveMarkdown($entry);
    }

    private function fingerprint(): string
    {
        return Plugin::getInstance()->geoMarkdownExport->settingsFingerprint($this->primarySiteId());
    }

    private function sitemapSettings(): SitemapSettings
    {
        return Plugin::getInstance()->siteSettings->getSitemap($this->primarySiteId());
    }

    private function primarySiteId(): int
    {
        return (int) Craft::$app->getSites()->getPrimarySite()->id;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function storedRow(Entry $entry): ?array
    {
        return Plugin::getInstance()->geoMarkdownStore->find((int) $entry->siteId, (int) $entry->id);
    }
}
