<?php

namespace anvildev\beacon\jobs;

use anvildev\beacon\integrations\CommerceIntegration;
use anvildev\beacon\Plugin;
use Craft;
use craft\db\Query;
use craft\i18n\Translation;
use craft\queue\BaseJob;

/**
 * Async generation of GEO Markdown for a single element (Entry or Product).
 *
 * Pre-generated rows are written to {{%beacon_geo_markdown}} via
 * {@see \anvildev\beacon\services\GeoMarkdownStore::put()}. On-demand
 * requests served by the controllers/negotiator hit the same store, so
 * pre-generation just warms what the on-demand path would write anyway.
 */
class GenerateGeoMarkdownJob extends BaseJob
{
    private const DESCRIPTION = 'jobs.geoMarkdown.generating.geo.markdown.element';

    public int $siteId = 0;
    public int $elementId = 0;

    /**
     * @param \craft\queue\QueueInterface $queue
     */
    public function execute($queue): void
    {
        if ($this->siteId <= 0 || $this->elementId <= 0) {
            return;
        }

        $element = CommerceIntegration::findLiveMarkdownElement('id', $this->elementId, $this->siteId);
        $markdown = $element !== null ? Plugin::$plugin->geoMarkdownExport->exportElement($element) : null;

        if ($markdown === null) {
            Plugin::$plugin->geoMarkdownStore->clear($this->siteId, $this->elementId);
            return;
        }

        Plugin::$plugin->geoMarkdownStore->put($this->siteId, $this->elementId, $markdown);
        Craft::info(
            sprintf('GEO export pre-generated for elementId=%d siteId=%d', $this->elementId, $this->siteId),
            'beacon',
        );
    }

    /**
     * The number of these jobs that wait in Craft's database queue. Failed jobs
     * do not count, because they do not run again until someone retries them.
     *
     * The description is stored as a message key (Translation::prep()), so the
     * match does not depend on the language of the request that pushed the job
     * (issue #97). Jobs pushed before this change have a translated description
     * and do not count.
     *
     * @since 1.9.0
     */
    public static function queuedCount(): int
    {
        // t9n:["beacon","jobs.geoMarkdown.generating.geo.markdown.element",{"id":…}]
        $prefix = rtrim(Translation::prep('beacon', self::DESCRIPTION), ']');

        return (int) (new Query())
            ->from(['{{%queue}}'])
            ->where(['like', 'description', $prefix . ',%', false])
            ->andWhere(['fail' => false])
            ->count();
    }

    protected function defaultDescription(): ?string
    {
        // Craft translates the stored key for each CP user when it shows the queue.
        return Translation::prep('beacon', self::DESCRIPTION, ['id' => $this->elementId]);
    }
}
