<?php

namespace anvildev\beacon\widgets;

use anvildev\beacon\integrations\CommerceIntegration;
use anvildev\beacon\Plugin;
use Craft;
use craft\base\ElementInterface;
use craft\base\Widget;
use craft\db\Query;
use craft\elements\Entry;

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
    private const BATCH_SIZE = 200;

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
        return Craft::$app->getView()->renderTemplate('beacon/_widgets/markdown-coverage', [
            'data' => Craft::$app->getCache()->getOrSet(
                "beacon.markdownCoverage:$siteId",
                fn() => $this->loadData($siteId),
                60,
            ),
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

        // The same rule as the export routes (issue #91): an element counts when
        // markdownUrl() gives a URL, and it is generated when it has a current row.
        $export = $plugin->geoMarkdownExport;
        $rowDates = $plugin->geoMarkdownStore->currentRowDates($siteId);
        $allowlist = $settings->geoMarkdownSectionAllowlist;
        $rows = [];
        foreach ($allowlist !== [] ? $allowlist : array_map(static fn($s) => (string) $s->handle, Craft::$app->getEntries()->getAllSections()) as $handle) {
            if (!CommerceIntegration::isPlaceholderHandle($handle)) {
                $rows[$handle] = ['handle' => $handle, 'total' => 0, 'generated' => 0];
            }
        }
        $lastGenerated = null;
        $count = static function(ElementInterface $element, string $handle) use ($export, $rowDates, &$rows, &$lastGenerated): void {
            if ($export->markdownUrl($element) === null) {
                return;
            }
            $rows[$handle] ??= ['handle' => $handle, 'total' => 0, 'generated' => 0];
            $rows[$handle]['total']++;
            $id = (int) $element->id;
            if (array_key_exists($id, $rowDates)) {
                $rows[$handle]['generated']++;
                $date = $rowDates[$id];
                if ($date !== null && ($lastGenerated === null || $date > $lastGenerated)) {
                    $lastGenerated = $date;
                }
            }
        };

        foreach (Entry::find()->siteId($siteId)->status(Entry::STATUS_LIVE)->uri(':notempty:')->each(self::BATCH_SIZE) as $entry) {
            /** @var Entry $entry */
            $count($entry, (string) $entry->getSection()?->handle);
        }
        if (CommerceIntegration::isMarkdownEligible()) {
            /** @phpstan-ignore-next-line — Commerce is an optional dependency */
            $productClass = \craft\commerce\elements\Product::class;
            foreach ($productClass::find()->siteId($siteId)->status($productClass::STATUS_LIVE)->each(self::BATCH_SIZE) as $product) {
                $count($product, CommerceIntegration::SCOPE);
            }
        }

        $bySection = array_values($rows);
        $totalEligible = array_sum(array_column($bySection, 'total'));
        $totalGenerated = array_sum(array_column($bySection, 'generated'));

        return [
            'enabled' => true,
            'totalEligible' => $totalEligible,
            'totalGenerated' => $totalGenerated,
            'coveragePercent' => $totalEligible > 0 ? intdiv($totalGenerated * 100, $totalEligible) : 0,
            'lastGenerated' => $lastGenerated,
            'queueDepth' => (int) (new Query())
                ->from(['{{%queue}}'])
                ->where(['like', 'description', 'Generating GEO Markdown'])
                ->count(),
            'bySection' => $bySection,
        ];
    }
}
