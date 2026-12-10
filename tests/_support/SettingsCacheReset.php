<?php

namespace anvildev\beacon\tests\_support;

use anvildev\beacon\Plugin;
use anvildev\beacon\records\SettingsRecord;
use ReflectionObject;

/**
 * Drops both caches of the global settings: the per-request copy in
 * SettingsService and the cross-request RecordCache entry, which the test
 * transaction does not roll back. The next get() then reads the database.
 */
trait SettingsCacheReset
{
    private function clearSettingsCache(): void
    {
        SettingsRecord::invalidateCacheTag();
        $settingsService = Plugin::getInstance()->settings;
        $cached = (new ReflectionObject($settingsService))->getProperty('cached');
        $cached->setAccessible(true);
        $cached->setValue($settingsService, null);
    }
}
