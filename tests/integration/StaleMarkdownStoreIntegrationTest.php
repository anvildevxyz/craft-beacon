<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\console\controllers\MarkdownController;
use anvildev\beacon\controllers\GeoExportController;
use anvildev\beacon\Plugin;
use anvildev\beacon\tests\_support\MarkdownEntryFixtures;
use Craft;
use craft\elements\Entry;
use craft\test\TestCase;
use yii\web\NotFoundHttpException;

/**
 * Issue #88: a stored Markdown row must not be served after Beacon stops
 * exporting the element. Each test stores a row first, so that it checks the
 * order of the export checks and the store lookup.
 *
 * @group requires-craft
 */
class StaleMarkdownStoreIntegrationTest extends TestCase
{
    use MarkdownEntryFixtures;

    private const STORED = "# Stored row\n";

    protected function _before(): void
    {
        parent::_before();
        $this->enableGeoMarkdown();
    }

    protected function _after(): void
    {
        $this->restoreGeoMarkdownSettings();
        parent::_after();
    }

    public function testAValidStoredRowIsServedFromTheStore(): void
    {
        $entry = $this->storedEntry('valid');

        $this->assertSame(self::STORED, Plugin::getInstance()->geoMarkdownExport->resolveMarkdown($entry));
    }

    public function testAStoredRowIsNotServedWhenTheSectionLeavesTheAllowlist(): void
    {
        $entry = $this->storedEntry('allowlist');
        Plugin::getInstance()->settings->get()->geoMarkdownSectionAllowlist = ['someOtherSection'];

        $this->assertStaleRowIsNotServed($entry);
    }

    public function testAStoredRowIsNotServedWhenGeoMarkdownIsOff(): void
    {
        $entry = $this->storedEntry('geo-off');
        Plugin::getInstance()->settings->get()->geoMarkdownEnabled = false;

        $this->assertStaleRowIsNotServed($entry);
    }

    public function testAStoredRowIsNotServedForTheExcludeOverride(): void
    {
        $entry = $this->storedEntry('excluded', ['aiMarkdown' => ['enabled' => 'exclude']]);

        $this->assertStaleRowIsNotServed($entry);
    }

    public function testTheExportByIdServesAStoredRowWhenGeoMarkdownIsOn(): void
    {
        $entry = $this->storedEntry('by-id-on');

        $response = (new GeoExportController('geo-export', Craft::$app))->actionIndex((int) $entry->id);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(self::STORED, $response->content);
    }

    public function testTheExportByIdGivesNotFoundWhenGeoMarkdownIsOff(): void
    {
        $entry = $this->storedEntry('by-id-off');
        Plugin::getInstance()->settings->get()->geoMarkdownEnabled = false;

        $this->expectException(NotFoundHttpException::class);
        (new GeoExportController('geo-export', Craft::$app))->actionIndex((int) $entry->id);
    }

    public function testSyncGenerateDeletesTheStoredRowOfASkippedEntry(): void
    {
        $exported = $this->createGuideEntry('generated');
        $skipped = $this->storedEntry('generate-skipped', ['aiMarkdown' => ['enabled' => 'exclude']]);

        $controller = new MarkdownController('markdown', Plugin::getInstance());
        $controller->sync = true;
        $controller->section = 'mdGuides';
        $controller->type = 'entries';
        ob_start();
        $controller->actionGenerate();
        ob_end_clean();

        $this->assertNotNull($this->storedRow($exported), 'the exported entry gets a row');
        $this->assertNull($this->storedRow($skipped), 'the stale row of the skipped entry is deleted');
    }

    /**
     * @param array<string,mixed> $seoValue
     */
    private function storedEntry(string $slug, array $seoValue = []): Entry
    {
        $entry = $this->createGuideEntry($slug, $seoValue);
        // Saving the entry clears its row, so store the row after the save.
        Plugin::getInstance()->geoMarkdownExport->storeMarkdown((int) $entry->siteId, (int) $entry->id, self::STORED);
        $this->assertNotNull($this->storedRow($entry), 'the row is stored');
        return $entry;
    }

    private function assertStaleRowIsNotServed(Entry $entry): void
    {
        $this->assertNull(Plugin::getInstance()->geoMarkdownExport->resolveMarkdown($entry), 'the stale row is not served');
        // A request never writes: the row stays until `beacon/markdown/clear`.
        $this->assertNotNull($this->storedRow($entry), 'the request does not delete the row');
    }

    /**
     * @return array<string,mixed>|null
     */
    private function storedRow(Entry $entry): ?array
    {
        return Plugin::getInstance()->geoMarkdownStore->find((int) $entry->siteId, (int) $entry->id);
    }
}
