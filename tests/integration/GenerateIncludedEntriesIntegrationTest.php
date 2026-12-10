<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\console\controllers\MarkdownController;
use anvildev\beacon\Plugin;
use anvildev\beacon\tests\_support\MarkdownEntryFixtures;
use craft\db\Query;
use craft\elements\Entry;
use craft\test\TestCase;

/**
 * Issue #96: `markdown generate` also builds the entries outside the section
 * allowlist that Beacon exports because of the "include" override.
 *
 * @group requires-craft
 */
class GenerateIncludedEntriesIntegrationTest extends TestCase
{
    use MarkdownEntryFixtures;

    protected function _before(): void
    {
        parent::_before();
        $this->enableGeoMarkdown();
        Plugin::getInstance()->settings->get()->geoMarkdownSectionAllowlist = ['someOtherSection'];
    }

    protected function _after(): void
    {
        $this->restoreGeoMarkdownSettings();
        parent::_after();
    }

    public function testAnIncludedEntryOutsideTheAllowlistGetsARow(): void
    {
        $included = $this->createGuideEntry('included', ['aiMarkdown' => ['enabled' => 'include']]);
        $outside = $this->createGuideEntry('outside');

        $this->generate();

        $this->assertNotNull($this->storedRow($included), 'Beacon exports the included entry, so it gets a row');
        $this->assertNull($this->storedRow($outside), 'an entry outside the allowlist without the override gets no row');
    }

    public function testASectionFilterKeepsTheCommandToThatSection(): void
    {
        $included = $this->createGuideEntry('included-filtered', ['aiMarkdown' => ['enabled' => 'include']]);

        $this->generate(section: 'someOtherSection');

        $this->assertNull($this->storedRow($included));
    }

    public function testTheLimitAlsoCountsTheIncludedEntries(): void
    {
        $this->createGuideEntry('included-1', ['aiMarkdown' => ['enabled' => 'include']]);
        $this->createGuideEntry('included-2', ['aiMarkdown' => ['enabled' => 'include']]);

        $this->generate(limit: 1);

        $this->assertSame(1, (int) (new Query())->from('{{%beacon_geo_markdown}}')->count());
    }

    private function generate(?string $section = null, ?int $limit = null): void
    {
        $controller = new MarkdownController('markdown', Plugin::getInstance());
        $controller->sync = true;
        $controller->type = 'entries';
        $controller->section = $section;
        $controller->limit = $limit;
        ob_start();
        $controller->actionGenerate();
        ob_end_clean();
    }

    private function storedRow(Entry $entry): ?array
    {
        return Plugin::getInstance()->geoMarkdownStore->find((int) $entry->siteId, (int) $entry->id);
    }
}
