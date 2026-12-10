<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\enums\RenderCacheType;
use anvildev\beacon\models\Settings;
use anvildev\beacon\Plugin;
use anvildev\beacon\records\SettingsRecord;
use Craft;
use craft\test\TestCase;
use ReflectionObject;

/**
 * Issue #93: a save of the global settings clears the render cache of each
 * output that reads a changed setting, and keeps the others.
 *
 * @group requires-craft
 */
class SettingsRenderCacheInvalidationIntegrationTest extends TestCase
{
    private Settings $saved;
    private int $siteId;

    protected function _before(): void
    {
        parent::_before();
        $this->saved = clone Plugin::getInstance()->settings->get();
        $this->siteId = (int) Craft::$app->getSites()->getPrimarySite()->id;
        // The first save creates the settings row, so all its attributes count as changed.
        Plugin::getInstance()->settings->save($this->saved);
        $cache = Plugin::getInstance()->renderCache;
        foreach ([RenderCacheType::LlmsTxt, RenderCacheType::Schemamap, RenderCacheType::Sitemap] as $type) {
            $cache->set($this->siteId, $type, null, 'cached ' . $type->value);
        }
    }

    protected function _after(): void
    {
        Plugin::getInstance()->settings->save($this->saved);
        $this->clearSettingsCache();
        Plugin::getInstance()->renderCache->flush();
        parent::_after();
    }

    public function testASaveWithoutChangesKeepsEveryCachedOutput(): void
    {
        $this->saveSettings(static function(Settings $s): void {
        });

        $this->assertCached([RenderCacheType::LlmsTxt, RenderCacheType::Schemamap, RenderCacheType::Sitemap]);
    }

    public function testChangedEntryTypeDefaultsClearTheLlmsTxtCache(): void
    {
        $this->saveSettings(static fn(Settings $s) => $s->entryTypeMetaDefaults = ['news' => ['article' => ['descriptionField' => 'summary']]]);

        $this->assertNotCached(RenderCacheType::LlmsTxt);
        $this->assertCached([RenderCacheType::Schemamap, RenderCacheType::Sitemap]);
    }

    /**
     * @dataProvider identityChanges
     */
    public function testAChangedIdentitySettingClearsTheSchemamapCache(callable $change): void
    {
        $this->saveSettings($change);

        $this->assertNotCached(RenderCacheType::Schemamap);
        $this->assertCached([RenderCacheType::LlmsTxt, RenderCacheType::Sitemap]);
    }

    /**
     * @return array<string, array{callable}>
     */
    public static function identityChanges(): array
    {
        return [
            'organization name' => [static fn(Settings $s) => $s->organizationName = 'Beacon Test Org'],
            'identity type' => [static fn(Settings $s) => $s->identityType = $s->identityType === 'Person' ? 'Organization' : 'Person'],
            'identity details' => [static fn(Settings $s) => $s->identityAdvanced = ['description' => 'Beacon test description']],
            'social profiles' => [static fn(Settings $s) => $s->socialProfiles = ['x' => 'https://example.com/beacon-test']],
        ];
    }

    private function saveSettings(callable $change): void
    {
        // Load the stored values first, so the change is compared with the database.
        $this->clearSettingsCache();
        $settings = clone Plugin::getInstance()->settings->get();
        $change($settings);
        Plugin::getInstance()->settings->save($settings);
    }

    /**
     * @param list<RenderCacheType> $types
     */
    private function assertCached(array $types): void
    {
        foreach ($types as $type) {
            $this->assertNotNull(Plugin::getInstance()->renderCache->get($this->siteId, $type), $type->value . ' stays cached');
        }
    }

    private function assertNotCached(RenderCacheType $type): void
    {
        $this->assertNull(Plugin::getInstance()->renderCache->get($this->siteId, $type), $type->value . ' is cleared');
    }

    private function clearSettingsCache(): void
    {
        SettingsRecord::invalidateCacheTag();
        $settingsService = Plugin::getInstance()->settings;
        $cached = (new ReflectionObject($settingsService))->getProperty('cached');
        $cached->setAccessible(true);
        $cached->setValue($settingsService, null);
    }
}
