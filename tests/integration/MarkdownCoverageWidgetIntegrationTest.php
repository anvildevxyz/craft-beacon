<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\Plugin;
use anvildev\beacon\tests\_support\MarkdownEntryFixtures;
use anvildev\beacon\widgets\MarkdownCoverageWidget;
use Craft;
use craft\elements\Entry;
use craft\test\TestCase;
use ReflectionObject;

/**
 * Issue #91: the coverage widget counts the elements that Beacon exports, and
 * only the rows that Beacon serves.
 *
 * @group requires-craft
 */
class MarkdownCoverageWidgetIntegrationTest extends TestCase
{
    use MarkdownEntryFixtures;

    protected function _before(): void
    {
        parent::_before();
        $this->enableGeoMarkdown();
        // Count only the test section, so entries of other fixtures do not interfere.
        Plugin::getInstance()->settings->get()->geoMarkdownSectionAllowlist = ['mdGuides'];
    }

    protected function _after(): void
    {
        $this->restoreGeoMarkdownSettings();
        parent::_after();
    }

    public function testOnlyEntriesThatBeaconExportsCount(): void
    {
        $this->createGuideEntry('exported');
        $this->createGuideEntry('noindex', ['robots' => ['noindex' => true]]);
        $this->createGuideEntry('excluded', ['aiMarkdown' => ['enabled' => 'exclude']]);

        $this->assertSame(['handle' => 'mdGuides', 'total' => 1, 'generated' => 0], $this->row('mdGuides'));
    }

    public function testAnIncludedEntryOutsideTheAllowlistCounts(): void
    {
        $this->createGuideEntry('included', ['aiMarkdown' => ['enabled' => 'include']]);
        Plugin::getInstance()->settings->get()->geoMarkdownSectionAllowlist = ['someOtherSection'];

        $this->assertSame(1, $this->row('mdGuides')['total'] ?? null);
    }

    public function testOnlyCurrentRowsOfExportedEntriesCountAsGenerated(): void
    {
        $current = $this->createGuideEntry('current');
        $stale = $this->createGuideEntry('stale');
        $excluded = $this->createGuideEntry('excluded-with-row', ['aiMarkdown' => ['enabled' => 'exclude']]);
        $this->storeRow($current, '2026-01-03 10:00:00');
        $this->storeRow($stale, '2026-01-05 10:00:00', 'an-old-fingerprint');
        $this->storeRow($excluded, '2026-01-07 10:00:00');

        $data = $this->loadData();

        $this->assertSame(['handle' => 'mdGuides', 'total' => 2, 'generated' => 1], $this->row('mdGuides', $data));
        $this->assertSame(50, $data['coveragePercent']);
        $this->assertSame('2026-01-03 10:00:00', $data['lastGenerated'], 'stale rows and rows of skipped entries do not count');
    }

    public function testAnAllowlistedSectionWithoutEntriesIsListed(): void
    {
        $this->createGuideSection();

        $this->assertSame(['handle' => 'mdGuides', 'total' => 0, 'generated' => 0], $this->row('mdGuides'));
    }

    private function storeRow(Entry $entry, string $dateGenerated, ?string $settingsHash = null): void
    {
        $siteId = (int) $entry->siteId;
        Plugin::getInstance()->geoMarkdownStore->put($siteId, (int) $entry->id, "# Stored\n");
        $update = ['dateGenerated' => $dateGenerated];
        if ($settingsHash !== null) {
            $update['settingsHash'] = $settingsHash;
        }
        Craft::$app->getDb()->createCommand()
            ->update('{{%beacon_geo_markdown}}', $update, ['siteId' => $siteId, 'elementId' => (int) $entry->id])
            ->execute();
    }

    /**
     * @param array<string,mixed>|null $data
     * @return array{handle:string,total:int,generated:int}|null
     */
    private function row(string $handle, ?array $data = null): ?array
    {
        foreach (($data ?? $this->loadData())['bySection'] as $row) {
            if ($row['handle'] === $handle) {
                return $row;
            }
        }
        return null;
    }

    /**
     * @return array<string,mixed>
     */
    private function loadData(): array
    {
        $widget = new MarkdownCoverageWidget();
        $method = (new ReflectionObject($widget))->getMethod('loadData');
        $method->setAccessible(true);
        return $method->invoke($widget, (int) Craft::$app->getSites()->getPrimarySite()->id);
    }
}
