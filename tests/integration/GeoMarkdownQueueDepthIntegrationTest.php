<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\jobs\GenerateGeoMarkdownJob;
use Craft;
use craft\i18n\Translation;
use craft\test\TestCase;

/**
 * Issue #97: the coverage widget counts the queued Markdown jobs in every
 * language. The job stores its description as a message key.
 *
 * @group requires-craft
 */
class GeoMarkdownQueueDepthIntegrationTest extends TestCase
{
    public function testAJobPushedInAnyLanguageIsCounted(): void
    {
        $before = GenerateGeoMarkdownJob::queuedCount();
        $language = Craft::$app->language;

        try {
            foreach (['en', 'de', 'ja'] as $pushLanguage) {
                Craft::$app->language = $pushLanguage;
                $this->queueRow((new GenerateGeoMarkdownJob(['siteId' => 1, 'elementId' => 7]))->getDescription());
            }
        } finally {
            Craft::$app->language = $language;
        }

        $this->assertSame($before + 3, GenerateGeoMarkdownJob::queuedCount());
    }

    public function testTheStoredKeyIsTranslatedForDisplay(): void
    {
        $description = (new GenerateGeoMarkdownJob(['siteId' => 1, 'elementId' => 7]))->getDescription();

        $language = Craft::$app->language;
        Craft::$app->language = 'de';
        try {
            $this->assertSame('GEO-Markdown für Element 7 wird erzeugt', Translation::translate((string) $description));
        } finally {
            Craft::$app->language = $language;
        }
    }

    public function testOtherJobsAreNotCounted(): void
    {
        $before = GenerateGeoMarkdownJob::queuedCount();

        $this->queueRow('Updating search indexes');
        $this->queueRow(Translation::prep('beacon', 'jobs.aiVisibility.run'));

        $this->assertSame($before, GenerateGeoMarkdownJob::queuedCount());
    }

    public function testAFailedJobIsNotCounted(): void
    {
        $before = GenerateGeoMarkdownJob::queuedCount();

        $this->queueRow((new GenerateGeoMarkdownJob(['siteId' => 1, 'elementId' => 7]))->getDescription(), failed: true);

        $this->assertSame($before, GenerateGeoMarkdownJob::queuedCount());
    }

    private function queueRow(?string $description, bool $failed = false): void
    {
        Craft::$app->getDb()->createCommand()->insert('{{%queue}}', [
            'job' => 'test',
            'description' => $description,
            'timePushed' => time(),
            'ttr' => 300,
            'fail' => $failed,
        ])->execute();
    }
}
