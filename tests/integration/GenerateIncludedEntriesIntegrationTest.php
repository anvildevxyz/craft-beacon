<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\Plugin;
use anvildev\beacon\tests\_support\MarkdownEntryFixtures;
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

        $this->runGenerate();

        $this->assertNotNull($this->storedRow($included), 'Beacon exports the included entry, so it gets a row');
        $this->assertNull($this->storedRow($outside), 'an entry outside the allowlist without the override gets no row');
    }

    public function testASectionFilterKeepsTheCommandToThatSection(): void
    {
        $included = $this->createGuideEntry('included-filtered', ['aiMarkdown' => ['enabled' => 'include']]);

        $this->runGenerate(section: 'someOtherSection');

        $this->assertNull($this->storedRow($included));
    }

    public function testTheLimitAlsoCountsTheIncludedEntries(): void
    {
        $first = $this->createGuideEntry('included-1', ['aiMarkdown' => ['enabled' => 'include']]);
        $second = $this->createGuideEntry('included-2', ['aiMarkdown' => ['enabled' => 'include']]);

        $this->runGenerate(limit: 1);

        $this->assertCount(1, array_filter([$this->storedRow($first), $this->storedRow($second)]));
    }
}
