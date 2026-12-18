<?php

namespace anvildev\beacon\services;

use anvildev\beacon\helpers\ElementBatch;
use anvildev\beacon\helpers\ElementHtmlRenderer;
use anvildev\beacon\helpers\GeoMarkdownFrontMatter;
use anvildev\beacon\helpers\SeoFieldReader;
use anvildev\beacon\helpers\Strings;
use anvildev\beacon\integrations\CommerceIntegration;
use anvildev\beacon\models\AiMarkdownOverride;
use anvildev\beacon\models\Settings;
use anvildev\beacon\Plugin;
use anvildev\beacon\services\markdown\HtmlChromeStripper;
use Craft;
use craft\base\ElementInterface;
use craft\elements\Entry;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\models\Section;
use yii\base\Component;

class GeoMarkdownExportService extends Component
{
    private ?HtmlChromeStripper $chromeStripper = null;

    private function chromeStripper(): HtmlChromeStripper
    {
        return $this->chromeStripper ??= new HtmlChromeStripper();
    }

    /**
     * Pre-generated row first, on-demand fallback (write-through) second —
     * the shared resolution {@see \anvildev\beacon\controllers\GeoExportController},
     * {@see \anvildev\beacon\web\GeoMarkdownNegotiator}, and
     * {@see \anvildev\beacon\services\WebMcpService} all use to serve an
     * element's Markdown from {@see GeoMarkdownStore}.
     *
     * The export checks run before the store lookup. A settings change, such as
     * the section allowlist or GEO Markdown off, does not clear stored rows, so a
     * row can outlive the export. Beacon does not serve such a stale row. It also
     * does not delete it here, so that a request for a skipped element never writes.
     * The checks read field values that the element already holds, so a store hit
     * stays one query.
     */
    public function resolveMarkdown(ElementInterface $element): ?string
    {
        $settings = Plugin::$plugin->settings->get();
        $store = Plugin::$plugin->geoMarkdownStore;
        $siteId = (int) $element->siteId;
        $elementId = (int) $element->id;

        if ($this->isSkipped($element, $settings)) {
            return null;
        }

        // A row that other settings built is stale: rebuild it and write it through.
        $row = $store->find($siteId, $elementId);
        if (
            $row !== null && is_string($row['markdown']) && $row['markdown'] !== ''
            // Before `craft up` adds the column, serve the row as before.
            && (!$store->hasSettingsHash() || $row['settingsHash'] === $this->settingsFingerprint($siteId))
        ) {
            $store->touchRequested($siteId, $elementId);
            return $row['markdown'];
        }

        $markdown = $this->buildMarkdown($element, $settings);
        $store->put($siteId, $elementId, $markdown);
        return $markdown;
    }

    /**
     * Fingerprint of everything outside the element that changes its built Markdown:
     * the Beacon version, the content settings, the section front matter of the site,
     * the URL config behind the `canonical` front matter, and the token estimator.
     * A stored row with another fingerprint is stale. Settings can come from
     * `config/beacon.php`, so this is checked on read, not on a settings save.
     * Template changes with `geoMarkdownFullPageRender` are not part of it.
     */
    public function settingsFingerprint(int $siteId): string
    {
        $settings = Plugin::$plugin->settings->get();
        return hash('sha256', Json::encode([
            Plugin::$plugin->getVersion(),
            $settings->geoMarkdownFullPageRender,
            $settings->geoMarkdownExcludedClasses,
            $settings->geoMarkdownBodyFieldHandle,
            $settings->geoMarkdownExcerptLength,
            $settings->geoMarkdownExcerptFallbackToDescription,
            $settings->geoMarkdownFrontMatterDefaults,
            $settings->entryTypeMetaDefaults,
            Plugin::$plugin->siteSettings->getSitemap($siteId)->geoMarkdownFrontMatter,
            // The unparsed value: `@web` parses differently in the console and on the web.
            // Not UrlHelper::siteUrl(), which adds the preview token in preview requests.
            Craft::$app->getSites()->getSiteById($siteId)?->getBaseUrl(false),
            Craft::$app->getConfig()->getGeneral()->omitScriptNameInUrls,
            Craft::$app->getConfig()->getGeneral()->usePathInfo,
            // Writes the `tokens` front matter; config can replace the component.
            get_class(Plugin::$plugin->tokenEstimator),
        ]));
    }

    /**
     * Build exportable Markdown for a live public element, or null when disallowed.
     * Returning null is the load-bearing signal: callers (GeoExportController,
     * GeoMarkdownNegotiator) translate it into a 404 — Markdown is a representation
     * choice, not an access boundary, so 403 would leak entry existence.
     */
    public function exportElement(ElementInterface $element): ?string
    {
        $settings = Plugin::$plugin->settings->get();
        return $this->isSkipped($element, $settings) ? null : $this->buildMarkdown($element, $settings);
    }

    /**
     * Builds the Markdown of an element that passed {@see exportSkipReason()}.
     */
    private function buildMarkdown(ElementInterface $element, Settings $settings): string
    {
        $body = $settings->geoMarkdownFullPageRender
            ? $this->buildFromRenderedTemplate($element, $settings->geoMarkdownExcludedClasses)
            : $this->buildFromBodyField($element, $settings);

        if ($settings->geoMarkdownExcerptLength !== null && $settings->geoMarkdownExcerptLength > 0) {
            $body = $this->truncateBody($body, $settings->geoMarkdownExcerptLength);
        }

        $title = trim((string) $element->title);
        $heading = $title !== '' ? '# ' . $title . "\n\n" : '';
        $content = $heading . trim($body);

        // Token estimate of the body lets agents size the fetch against a context
        // window before requesting it; emitted as a front-matter key (and as an
        // X-Token-Estimate response header by the controller).
        $tokens = Plugin::$plugin->tokenEstimator->estimate($content);
        $front = $this->buildFrontMatter($element, $settings, $tokens);
        $markdown = $front . $content;

        $this->logExportDebug(sprintf(
            'GEO export built for elementId=%d siteId=%d chars=%d',
            (int) $element->id,
            (int) $element->siteId,
            strlen($markdown),
        ));
        return $markdown;
    }

    /**
     * The live elements of a site that Beacon exports as Markdown, keyed by their
     * section handle (or the Commerce products scope). The same rule as the
     * export routes: an element is exported when markdownUrl() gives a URL.
     *
     * @return iterable<string, ElementInterface>
     * @since 1.9.0
     */
    public function exportedElements(int $siteId): iterable
    {
        yield from $this->exportedEntries($siteId);
        if (!CommerceIntegration::isMarkdownEligible()) {
            return;
        }
        /** @phpstan-ignore-next-line — Commerce is an optional dependency */
        $productClass = \craft\commerce\elements\Product::class;
        foreach (ElementBatch::each($productClass::find()->siteId($siteId)->status($productClass::STATUS_LIVE)) as $product) {
            if ($this->markdownUrl($product) !== null) {
                yield CommerceIntegration::SCOPE => $product;
            }
        }
    }

    /**
     * The live entries of a site that Beacon exports as Markdown, keyed by their
     * section handle. Entries of the excluded sections are not loaded, for
     * example to find only the "include" overrides outside the allowlist.
     *
     * @param list<string> $excludeSections Section handles; placeholder handles are ignored
     * @return iterable<string, Entry>
     * @since 1.9.0
     */
    public function exportedEntries(int $siteId, array $excludeSections = []): iterable
    {
        $query = Entry::find()->siteId($siteId)->status(Entry::STATUS_LIVE)->uri(':notempty:');
        $excludeSections = array_filter($excludeSections, static fn(string $handle) => !CommerceIntegration::isPlaceholderHandle($handle));
        if ($excludeSections !== []) {
            $query->section(['not', ...$excludeSections]);
        }
        foreach (ElementBatch::each($query) as $entry) {
            /** @var Entry $entry */
            if ($this->markdownUrl($entry) !== null) {
                yield $this->sectionHandle($entry->getSection()) => $entry;
            }
        }
    }

    /**
     * The public URL of the element's Markdown export (an entry, or a Commerce
     * product), or null when Beacon does not serve one. With the `.md` suffix setting on, this is `/{uri}.md`;
     * otherwise (and for the homepage) it is `/geo/export?id=…`.
     *
     * @since 1.9.0
     */
    public function markdownUrl(ElementInterface $element): ?string
    {
        // A draft or revision (Live Preview, preview tokens) gets the URL of its live
        // element: the export routes serve only live elements. An unpublished draft
        // is its own canonical element, so it gets null.
        $element = $element->getCanonical();
        $settings = Plugin::$plugin->settings->get();
        if (!self::isServedByExportRoutes($element)
            || $this->exportSkipReason($element, $settings) !== null
            || $element->getUrl() === null
        ) {
            return null;
        }
        $siteId = (int) $element->siteId;
        $uri = (string) $element->uri;
        // Built from the URI, not the page URL, so it also works without pretty URLs (`index.php?p=`).
        if ($settings->geoMarkdownMdSuffixEnabled && !self::isHomepageUri($uri)) {
            return UrlHelper::siteUrl(trim($uri, '/') . '.md', null, null, $siteId);
        }

        return UrlHelper::siteUrl('geo/export', ['id' => (int) $element->id], null, $siteId);
    }

    /**
     * The export routes look up only entries, and Commerce products when the
     * Commerce gate is on (see {@see CommerceIntegration::findLiveMarkdownElement()}).
     */
    private static function isServedByExportRoutes(ElementInterface $element): bool
    {
        if ($element instanceof Entry) {
            return true;
        }

        return class_exists('craft\\commerce\\elements\\Product')
            && $element instanceof \craft\commerce\elements\Product
            && CommerceIntegration::isMarkdownEligible();
    }

    /**
     * Whether an entry URI is the homepage (`''`, `/` or `__home__`). The homepage
     * has no `.md` URL: `https://example.com.md` is a different domain.
     */
    public static function isHomepageUri(string $uri): bool
    {
        return trim($uri, '/') === '' || $uri === '__home__';
    }

    /**
     * Returns true, and writes the reason to the debug log, when Beacon does not export the element.
     */
    private function isSkipped(ElementInterface $element, Settings $settings): bool
    {
        $skipReason = $this->exportSkipReason($element, $settings);
        if ($skipReason === null) {
            return false;
        }
        $this->logExportDebug('GEO export skipped: ' . $skipReason);
        return true;
    }

    /**
     * Why Beacon does not export the element, or null when it does.
     */
    private function exportSkipReason(ElementInterface $element, Settings $settings): ?string
    {
        if (!$settings->geoMarkdownEnabled) {
            return 'geoMarkdownEnabled=false';
        }
        if ($element->getIsDraft() || $element->getIsUnpublishedDraft() || $element->getIsRevision()) {
            return 'draft/revision element';
        }
        if ($element->getStatus() !== 'live') {
            return 'element status not live';
        }
        if (SeoFieldReader::isNoIndexFor($element)) {
            return 'noindex is set';
        }
        $aiMarkdown = SeoFieldReader::readAiMarkdownFor($element);
        if ($aiMarkdown->enabled === AiMarkdownOverride::ENABLED_EXCLUDE) {
            return 'per-element override = exclude';
        }
        if ($aiMarkdown->enabled !== AiMarkdownOverride::ENABLED_INCLUDE && !$this->isElementEligible($element, $settings)) {
            return 'element is not eligible (allowlist or commerce gate)';
        }

        return null;
    }

    /**
     * Per-request export skip/build diagnostics fire on every Markdown
     * negotiation, so — like the meta-resolver and Server-Timing diagnostics —
     * they're gated behind `BEACON_META_DEBUG=1` or Craft's devMode to keep the
     * production log quiet under bot traffic. Genuine failures still log at
     * warning level, ungated.
     */
    private function logExportDebug(string $message): void
    {
        if (Craft::$app === null) {
            return;
        }
        if (getenv('BEACON_META_DEBUG') === '1' || Craft::$app->getConfig()->getGeneral()->devMode) {
            Craft::info($message, 'beacon');
        }
    }

    /**
     * @param list<string> $excludedClasses
     */
    private function buildFromRenderedTemplate(ElementInterface $element, array $excludedClasses): string
    {
        $html = $this->renderElementHtml($element);
        if ($html === null) {
            return $this->buildFromBodyField($element, Plugin::$plugin->settings->get());
        }

        $stripper = $this->chromeStripper();
        $html = $stripper->stripYiiBlockMarkers($html);
        $html = $stripper->extractMarkedContent($html);
        if ($excludedClasses !== []) {
            $html = $stripper->stripElementsWithClasses($html, $excludedClasses);
        }

        return $stripper->htmlToMarkdown($html);
    }

    public function renderElementHtml(ElementInterface $element): ?string
    {
        return ElementHtmlRenderer::render($element);
    }

    private function buildFromBodyField(ElementInterface $element, Settings $settings): string
    {
        $bodyField = trim($settings->geoMarkdownBodyFieldHandle) ?: 'body';
        $body = $this->resolveBodyText($element, $bodyField) ?? '';
        if ($body === '' && $settings->geoMarkdownExcerptFallbackToDescription) {
            $body = SeoFieldReader::descriptionFor($element, $settings->entryTypeMetaDefaults) ?? '';
        }
        return $body;
    }

    /**
     * Layers Site → Section → Element → per-element SEO field front matter.
     * The SEO field override wins even over auto-derived keys (title, canonical, lastUpdated).
     */
    private function buildFrontMatter(ElementInterface $element, Settings $settings, int $tokens = 0): string
    {
        return GeoMarkdownFrontMatter::render(GeoMarkdownFrontMatter::mergeLayers(
            $tokens > 0 ? ['tokens' => $tokens] : [],
            $settings->geoMarkdownFrontMatterDefaults,
            $this->sectionFrontMatter($element),
            $this->elementFrontMatter($element),
            SeoFieldReader::readAiMarkdownFor($element)->customFrontMatter,
        ));
    }

    /**
     * @return array<string,scalar|null>
     */
    private function elementFrontMatter(ElementInterface $element): array
    {
        $url = $element->getUrl();
        return array_filter([
            'title' => (string) $element->title,
            'canonical' => is_string($url) ? $url : '',
            'lastUpdated' => $element->dateUpdated?->format('c') ?? '',
        ], static fn(string|int|float|bool|null $v): bool => $v !== '' && $v !== null);
    }

    /**
     * @return array<string,scalar|null>
     */
    private function sectionFrontMatter(ElementInterface $element): array
    {
        if (!$element instanceof Entry) {
            return [];
        }
        $handle = $this->sectionHandle($element->getSection());
        if ($handle === '') {
            return [];
        }
        $sitemapSettings = Plugin::$plugin->siteSettings->getSitemap((int) $element->siteId);
        return $sitemapSettings->geoMarkdownFrontMatter[$handle] ?? [];
    }

    /**
     * Entry: section allowlist (empty = all). Product: Commerce eligibility gate.
     * Other element types are always eligible as an extension point.
     */
    private function isElementEligible(ElementInterface $element, Settings $settings): bool
    {
        if ($element instanceof Entry) {
            return $this->isAllowedSection($element, $settings->geoMarkdownSectionAllowlist);
        }

        if (class_exists('craft\\commerce\\elements\\Product') && $element instanceof \craft\commerce\elements\Product) {
            return \anvildev\beacon\integrations\CommerceIntegration::isMarkdownEligible();
        }

        return true;
    }

    private function truncateBody(string $body, int $maxChars): string
    {
        return Strings::truncateAtWord($body, $maxChars);
    }

    private function resolveBodyText(ElementInterface $element, string $primaryHandle): ?string
    {
        $layout = $element->getFieldLayout();
        foreach (array_unique(array_filter([$primaryHandle, 'body', 'content', 'articleBody', 'description'])) as $handle) {
            if ($layout?->getFieldByHandle($handle) === null) {
                continue;
            }
            $value = $element->getFieldValue($handle);
            if ($value === null || $value === '') {
                continue;
            }
            if (is_string($value)) {
                return trim($value);
            }
            if ($value instanceof \Twig\Markup) {
                return $this->chromeStripper()->flattenHtml((string) $value);
            }
        }

        return null;
    }

    /**
     * Section gate for entries. Empty allowlist means "all sections are eligible".
     *
     * @param list<string> $allowlist
     */
    private function isAllowedSection(Entry $entry, array $allowlist): bool
    {
        if ($allowlist === []) {
            return true;
        }
        $handle = $this->sectionHandle($entry->getSection());
        return $handle !== '' && in_array($handle, $allowlist, true);
    }

    /**
     * Section handle for an element's section, or '' when the section is
     * missing or carries no handle.
     */
    private function sectionHandle(?Section $section): string
    {
        return $section?->handle !== null ? trim($section->handle) : '';
    }
}
