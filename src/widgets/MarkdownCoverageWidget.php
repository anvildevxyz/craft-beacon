<?php

namespace anvildev\beacon\widgets;

use anvildev\beacon\integrations\CommerceIntegration;
use anvildev\beacon\jobs\GenerateGeoMarkdownJob;
use anvildev\beacon\Plugin;
use Craft;
use craft\base\Widget;

/**
 * @phpstan-type MarkdownCoverageSectionRow array{handle: string, total: int, generated: int}
 * @phpstan-type MarkdownCoverageWidgetData array{
 *     enabled: bool,
 *     totalEligible: int,
 *     totalGenerated: int,
 *     coveragePercent: int,
 *     lastGenerated: ?string,
 *     queueDepth: int,
 *     bySection: list<MarkdownCoverageSectionRow>,
 * }
 */
final class MarkdownCoverageWidget extends Widget
{
    use DefaultsToTwoColumnsTrait;
    use RegistersBeaconCpAssetTrait;

    public static function displayName(): string
    {
        return Craft::t('beacon', 'widgets.markdownCoverage.geo.markdown.coverage');
    }

    public static function icon(): ?string
    {
        return 'list-check';
    }

    public function getTitle(): ?string
    {
        return Craft::t('beacon', 'widgets.markdownCoverage.geo.markdown.coverage');
    }

    public function getBodyHtml(): ?string
    {
        $this->registerBeaconCpAsset();
        $siteId = Craft::$app->getSites()->getCurrentSite()->id;
        $data = Craft::$app->getCache()->getOrSet(
            "beacon.markdownCoverage:$siteId",
            fn() => $this->loadData($siteId),
            // The counts load every live element, so a cache miss is not cheap.
            300,
        );
        if ($data['enabled']) {
            // One cheap COUNT on the shared queue, so it is always current.
            $data['queueDepth'] = GenerateGeoMarkdownJob::queuedCount();
        }
        return Craft::$app->getView()->renderTemplate('beacon/_widgets/markdown-coverage', [
            'data' => $data,
        ]);
    }

    /** @return MarkdownCoverageWidgetData */
    private function loadData(int $siteId): array
    {
        $plugin = Plugin::$plugin;
        $settings = $plugin->settings->get();

        if (!$settings->geoMarkdownEnabled) {
            return [
                'enabled' => false,
                'totalEligible' => 0,
                'totalGenerated' => 0,
                'coveragePercent' => 0,
                'lastGenerated' => null,
                'queueDepth' => 0,
                'bySection' => [],
            ];
        }

        // An element counts when Beacon exports it, and it is generated when it
        // has a row that the current settings built (issue #91).
        $export = $plugin->geoMarkdownExport;
        $rowDates = $plugin->geoMarkdownStore->currentRowDates($siteId, $export->settingsFingerprint($siteId));
        $allowlist = $settings->geoMarkdownSectionAllowlist;
        $handles = $allowlist !== [] ? $allowlist : array_column(Craft::$app->getEntries()->getAllSections(), 'handle');

        $rows = [];
        foreach ($handles as $handle) {
            if (!CommerceIntegration::isPlaceholderHandle($handle) || ($handle === CommerceIntegration::SCOPE && CommerceIntegration::isMarkdownEligible())) {
                $rows[$handle] = ['handle' => $handle, 'total' => 0, 'generated' => 0];
            }
        }
        $totalEligible = 0;
        $generatedDates = [];
        foreach ($export->exportedElements($siteId) as $handle => $element) {
            $rows[$handle] ??= ['handle' => $handle, 'total' => 0, 'generated' => 0];
            $rows[$handle]['total']++;
            $totalEligible++;
            $date = $rowDates[(int) $element->id] ?? null;
            if ($date !== null) {
                $rows[$handle]['generated']++;
                $generatedDates[] = $date;
            }
        }
        $totalGenerated = count($generatedDates);

        return [
            'enabled' => true,
            'totalEligible' => $totalEligible,
            'totalGenerated' => $totalGenerated,
            'coveragePercent' => $totalEligible > 0 ? intdiv($totalGenerated * 100, $totalEligible) : 0,
            'lastGenerated' => $generatedDates !== [] ? max($generatedDates) : null,
            'queueDepth' => 0, // Set outside the cache, in getBodyHtml().
            'bySection' => array_values($rows),
        ];
    }
}
