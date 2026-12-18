<?php

namespace anvildev\beacon;

use anvildev\beacon\elements\AuthorElement;
use anvildev\beacon\elements\RedirectElement;
use anvildev\beacon\elements\ShortLinkElement;
use anvildev\beacon\enums\Environment;
use anvildev\beacon\events\RegisterTrackingProvidersEvent;
use anvildev\beacon\gql\mutations\BeaconRedirectMutations;
use anvildev\beacon\gql\queries\BeaconPublicFilesQueries;
use anvildev\beacon\gql\queries\BeaconRedirectQueries;
use anvildev\beacon\gql\resolvers\EntryBeaconResolver;
use anvildev\beacon\gql\types\AlternateLinkType;
use anvildev\beacon\gql\types\BeaconPublicFilesType;
use anvildev\beacon\gql\types\BeaconRedirect404Type;
use anvildev\beacon\gql\types\BeaconRedirectType;
use anvildev\beacon\gql\types\BeaconResolvedRedirectType;
use anvildev\beacon\gql\types\BeaconShortLinkType;
use anvildev\beacon\gql\types\BeaconTrack404PayloadType;
use anvildev\beacon\gql\types\BreadcrumbItemType;
use anvildev\beacon\gql\types\OpenGraphType;
use anvildev\beacon\gql\types\SchemaArticleType;
use anvildev\beacon\gql\types\SchemaBreadcrumbListType;
use anvildev\beacon\gql\types\SchemaListItemType;
use anvildev\beacon\gql\types\SchemaNodeType;
use anvildev\beacon\gql\types\SchemaProductType;
use anvildev\beacon\gql\types\SeoMetaType;
use anvildev\beacon\gql\types\TwitterCardType;
use anvildev\beacon\helpers\BeaconPermissions;
use anvildev\beacon\helpers\GeoScoreScope;
use anvildev\beacon\helpers\Http;
use anvildev\beacon\integrations\CommerceIntegration;
use anvildev\beacon\jobs\LinkIndexEntryJob;
use anvildev\beacon\schemas\SchemaTemplate;
use anvildev\beacon\services\AiBotsService;
use anvildev\beacon\services\AiClient;
use anvildev\beacon\services\AiContentService;
use anvildev\beacon\services\AiCrawlerService;
use anvildev\beacon\services\AiUsageService;
use anvildev\beacon\services\AiVisibilityService;
use anvildev\beacon\services\BotLogService;
use anvildev\beacon\services\BotRegistry;
use anvildev\beacon\services\BreadcrumbService;
use anvildev\beacon\services\BundleRegistry;
use anvildev\beacon\services\EnvironmentMapper;
use anvildev\beacon\services\ExpressionEvaluator;
use anvildev\beacon\services\ExtraSitemapsService;
use anvildev\beacon\services\FeedService;
use anvildev\beacon\services\GeoExportThrottleService;
use anvildev\beacon\services\GeoMarkdownExportService;
use anvildev\beacon\services\GeoMarkdownStore;
use anvildev\beacon\services\GeoScoreService;
use anvildev\beacon\services\HreflangService;
use anvildev\beacon\services\IndexNowService;
use anvildev\beacon\services\Links;
use anvildev\beacon\services\llms\HeuristicTokenEstimator;
use anvildev\beacon\services\LlmsTxtService;
use anvildev\beacon\services\McpService;
use anvildev\beacon\services\McpTokenService;
use anvildev\beacon\services\MetaResolverService;
use anvildev\beacon\services\PublicFilesService;
use anvildev\beacon\services\Redirect404LogService;
use anvildev\beacon\services\RedirectImporter;
use anvildev\beacon\services\RedirectMatcher;
use anvildev\beacon\services\RedirectService;
use anvildev\beacon\services\RedirectSuggestionEngine;
use anvildev\beacon\services\RenderCacheService;
use anvildev\beacon\services\RetourImporter;
use anvildev\beacon\services\RobotsService;
use anvildev\beacon\services\SchemaContextBuilder;
use anvildev\beacon\services\SchemamapService;
use anvildev\beacon\services\SchemaService;
use anvildev\beacon\services\SchemaSourceCatalog;
use anvildev\beacon\services\SchemaSuggestionService;
use anvildev\beacon\services\SettingsService;
use anvildev\beacon\services\ShortLinkService;
use anvildev\beacon\services\SitemapService;
use anvildev\beacon\services\SiteSettingsService;
use anvildev\beacon\services\TrackingProviderRegistry;
use anvildev\beacon\services\TrackingService;
use anvildev\beacon\services\WebMcpService;
use anvildev\beacon\services\WikidataService;
use anvildev\beacon\tracking\providers\CustomScriptProvider;
use anvildev\beacon\tracking\providers\FacebookPixelProvider;
use anvildev\beacon\tracking\providers\GA4Provider;
use anvildev\beacon\tracking\providers\GTMProvider;
use anvildev\beacon\tracking\providers\MatomoProvider;
use anvildev\beacon\twig\GeoMarkdownExtension;
use anvildev\beacon\web\assets\cp\BeaconCpAsset;
use anvildev\beacon\web\GeoMarkdownNegotiator;
use anvildev\beacon\widgets\AiVisibilityWidget;
use anvildev\beacon\widgets\BotActivityWidget;
use anvildev\beacon\widgets\GeoScoreWidget;
use anvildev\beacon\widgets\IndexNowActivityWidget;
use anvildev\beacon\widgets\LinkGraphWidget;
use anvildev\beacon\widgets\MarkdownCoverageWidget;
use anvildev\beacon\widgets\RedirectActivityWidget;
use anvildev\beacon\widgets\SitemapHealthWidget;
use Craft;
use craft\base\Element;
use craft\base\Plugin as BasePlugin;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\events\DefineAttributeHtmlEvent;
use craft\events\DefineGqlTypeFieldsEvent;
use craft\events\DefineHtmlEvent;
use craft\events\ModelEvent;
use craft\events\MoveElementEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterCpAlertsEvent;
use craft\events\RegisterElementSortOptionsEvent;
use craft\events\RegisterElementTableAttributesEvent;
use craft\events\RegisterGqlMutationsEvent;
use craft\events\RegisterGqlQueriesEvent;
use craft\events\RegisterGqlSchemaComponentsEvent;
use craft\events\RegisterGqlTypesEvent;
use craft\events\RegisterPreviewTargetsEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\events\SiteEvent;
use craft\events\TemplateEvent;
use craft\gql\TypeManager;
use craft\helpers\Cp;
use craft\helpers\UrlHelper;
use craft\services\Dashboard;
use craft\services\Elements;
use craft\services\Fields;
use craft\services\Gc;
use craft\services\Gql;
use craft\services\Sites;
use craft\services\Structures;
use craft\services\UserPermissions;
use craft\web\Application as WebApplication;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\web\View;
use CraftCms\Cms\Asset\Policies\AssetPolicy;
use CraftCms\Cms\Mcp\CapabilityRegistry;
use CraftCms\Cms\Mcp\Events\CollectingAdminInstructions as NativeCollectingAdminInstructions;
use Illuminate\Support\Facades\Event as LaravelEvent;
use Illuminate\Support\Facades\Gate;
use yii\base\Event;

/**
 * @property-read ExpressionEvaluator $expressions
 * @property-read SchemaService $schema
 * @property-read BundleRegistry $bundles
 * @property-read BreadcrumbService $breadcrumbs
 * @property-read MetaResolverService $metaResolver
 * @property-read RenderCacheService $renderCache
 * @property-read BotRegistry $botRegistry
 * @property-read SitemapService $sitemap
 * @property-read RobotsService $robots
 * @property-read LlmsTxtService $llmsTxt
 * @property-read PublicFilesService $publicFiles
 * @property-read \anvildev\beacon\services\llms\TokenEstimatorInterface $tokenEstimator
 * @property-read BotLogService $botLog
 * @property-read RedirectMatcher $redirectMatcher
 * @property-read RedirectService $redirects
 * @property-read RedirectImporter $redirectImporter
 * @property-read RetourImporter $retourImporter
 * @property-read Redirect404LogService $redirect404Log
 * @property-read RedirectSuggestionEngine $redirectSuggestions
 * @property-read ShortLinkService $shortLinks
 * @property-read SettingsService $settings
 * @property-read SiteSettingsService $siteSettings
 * @property-read AiCrawlerService $aiCrawlers
 * @property-read AiBotsService $aiBots
 * @property-read HreflangService $hreflang
 * @property-read GeoMarkdownExportService $geoMarkdownExport
 * @property-read GeoMarkdownStore $geoMarkdownStore
 * @property-read GeoExportThrottleService $geoExportThrottle
 * @property-read GeoScoreService $geoScore
 * @property-read TrackingProviderRegistry $trackingRegistry
 * @property-read TrackingService $tracking
 * @property-read FeedService $feeds
 * @property-read ExtraSitemapsService $extraSitemaps
 * @property-read SchemaContextBuilder $schemaContext
 * @property-read SchemaSourceCatalog $schemaSources
 * @property-read SchemaSuggestionService $schemaSuggester
 * @property-read SchemamapService $schemamap
 * @property-read IndexNowService $indexNow
 * @property-read AiClient $aiClient
 * @property-read AiContentService $aiContent
 * @property-read AiVisibilityService $aiVisibility
 * @property-read AiUsageService $aiUsage
 * @property-read McpService $mcp
 * @property-read McpTokenService $mcpTokens
 * @property-read WikidataService $wikidata
 * @property-read WebMcpService $webMcp
 * @property-read \anvildev\beacon\services\Links $links
 */
class Plugin extends BasePlugin
{
    /**
     * Register extra sitemap URLs (and override core URLs) while Beacon builds {@see \anvildev\beacon\controllers\SitemapController}.
     *
     * Event class: {@see \anvildev\beacon\events\RegisterSitemapUrlsEvent}
     */
    public const EVENT_REGISTER_SITEMAP_URLS = 'registerSitemapUrls';

    /**
     * Register standalone sitemaps, each with its own `sitemap-{handle}.xml`
     * route and document. Their entries are not merged into `sitemap.xml`.
     *
     * Event class: {@see \anvildev\beacon\events\RegisterSitemapsEvent}
     *
     * @since 1.9.0
     */
    public const EVENT_REGISTER_SITEMAPS = 'registerSitemaps';

    /**
     * Fires before Beacon resolves an entry's meta, letting listeners pre-seed or
     * override the raw inputs that feed {@see \anvildev\beacon\services\MetaResolverService::resolve()}.
     *
     * Event class: {@see \anvildev\beacon\events\DefineMetaEvent}
     *
     * @since 1.0.0
     */
    public const EVENT_DEFINE_META = 'defineBeaconMeta';

    /**
     * Fires from {@see \anvildev\beacon\events\DefineSchemasEvent}. Listeners must
     * be idempotent: this can fire multiple times per request when
     * `beacon.schemas()` is called more than once. See the event class docblock.
     *
     * @since 1.0.0
     */
    public const EVENT_DEFINE_SCHEMAS = 'defineBeaconSchemas';

    /**
     * Fires after Beacon has resolved an entry's meta, letting listeners inspect
     * or mutate the final {@see \anvildev\beacon\models\SeoMeta} before it renders.
     *
     * Event class: {@see \anvildev\beacon\events\AfterResolveMetaEvent}
     *
     * @since 1.0.0
     */
    public const EVENT_AFTER_RESOLVE_META = 'afterResolveBeaconMeta';

    /**
     * Fires while Beacon assembles the raw `<meta>` tag list for `head()`, letting
     * listeners add, replace, or remove individual tags before they're rendered.
     *
     * Event class: {@see \anvildev\beacon\events\DefineMetaTagsEvent}
     *
     * @since 1.0.0
     */
    public const EVENT_DEFINE_META_TAGS = 'defineBeaconMetaTags';

    public static ?Plugin $plugin = null;

    /**
     * Set once a request's 404 has been considered for a redirect, so the Yii
     * and Laravel listeners cannot both record the hit.
     */
    private bool $missingRouteHandled = false;

    public bool $hasCpSettings = false;
    public bool $hasCpSection = true;
    public string $schemaVersion = '1.9.0';
    public $controllerNamespace = 'anvildev\\beacon\\controllers';

    /**
     * Beacon has no Craft-managed settings model (`hasCpSettings = false`);
     * `config/beacon.php` is read directly by SettingsService. Craft still
     * tries to apply that file as plugin settings on boot and would log a
     * warning per request — accept and ignore it so operator logs stay clean.
     *
     * @param array<string,mixed> $settings
     */
    public function setSettings(array $settings): void
    {
    }

    public function getVersion(): string
    {
        static $version = null;
        $version ??= (function(): string {
            $composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true);
            return is_array($composer) ? (string) ($composer['version'] ?? '0.0.0') : '0.0.0';
        })();
        return $version;
    }

    public function init(): void
    {
        parent::init();
        self::$plugin = $this;
        Craft::setAlias('@anvildev/beacon', $this->getBasePath());
        $this->registerCraftMcp();
        $this->registerLegacyAssetPolicy();

        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            $this->controllerNamespace = 'anvildev\\beacon\\console\\controllers';
        }

        $this->setComponents([
            'expressions' => ExpressionEvaluator::class,
            'schema' => function(): SchemaService {
                $evaluator = self::$plugin->expressions;
                $types = [
                    'Article', 'BlogPosting', 'NewsArticle', 'TechArticle', 'ScholarlyArticle',
                    'Product',
                    'Recipe', 'HowTo', 'Course',
                    'FAQPage', 'QAPage', 'ItemList', 'AboutPage', 'ContactPage',
                    'Review',
                    'Person', 'Organization', 'LocalBusiness', 'Restaurant', 'Store',
                    'Event', 'JobPosting',
                    'VideoObject', 'ImageObject', 'PodcastEpisode',
                    'SoftwareApplication',
                ];
                $config = Craft::$app->getConfig()->getConfigFromFile('beacon');
                if (is_array($config)) {
                    if (($config['fullSchemaCatalogue'] ?? false) === true) {
                        $types = array_values(array_unique([
                            ...$types,
                            ...\anvildev\beacon\schemas\GeneratedSchemaCatalogue::types(),
                        ]));
                    }
                    foreach ((array) ($config['schemaTypes'] ?? []) as $extra) {
                        if (is_string($extra) && $extra !== '' && !in_array($extra, $types, true)) {
                            $types[] = $extra;
                        }
                    }
                }
                $templates = [];
                foreach ($types as $type) {
                    $templates[$type] = fn() => new SchemaTemplate($evaluator, $type);
                }
                return new SchemaService($templates);
            },
            'bundles' => BundleRegistry::class,
            'breadcrumbs' => BreadcrumbService::class,
            'metaResolver' => MetaResolverService::class,
            'hreflang' => HreflangService::class,
            'geoMarkdownExport' => GeoMarkdownExportService::class,
            'geoMarkdownStore' => GeoMarkdownStore::class,
            'geoExportThrottle' => GeoExportThrottleService::class,
            'geoScore' => GeoScoreService::class,
            'renderCache' => RenderCacheService::class,
            'botRegistry' => BotRegistry::class,
            'sitemap' => SitemapService::class,
            'robots' => RobotsService::class,
            'llmsTxt' => LlmsTxtService::class,
            'publicFiles' => PublicFilesService::class,
            'botLog' => fn() => new BotLogService(self::$plugin->botRegistry),
            'redirectMatcher' => RedirectMatcher::class,
            'redirects' => fn() => new RedirectService(self::$plugin->redirectMatcher),
            'redirectImporter' => RedirectImporter::class,
            'retourImporter' => RetourImporter::class,
            'redirect404Log' => fn() => new Redirect404LogService(self::$plugin->botRegistry),
            'redirectSuggestions' => RedirectSuggestionEngine::class,
            'shortLinks' => ShortLinkService::class,
            'settings' => SettingsService::class,
            'siteSettings' => SiteSettingsService::class,
            'aiCrawlers' => AiCrawlerService::class,
            'aiBots' => AiBotsService::class,
            'trackingRegistry' => TrackingProviderRegistry::class,
            'tracking' => TrackingService::class,
            'feeds' => FeedService::class,
            'extraSitemaps' => ExtraSitemapsService::class,
            'schemaContext' => SchemaContextBuilder::class,
            'schemaSources' => SchemaSourceCatalog::class,
            'schemaSuggester' => SchemaSuggestionService::class,
            'schemamap' => SchemamapService::class,
            'indexNow' => IndexNowService::class,
            'aiClient' => AiClient::class,
            'aiContent' => AiContentService::class,
            'aiVisibility' => AiVisibilityService::class,
            'aiUsage' => AiUsageService::class,
            'mcp' => McpService::class,
            'mcpTokens' => McpTokenService::class,
            'tokenEstimator' => HeuristicTokenEstimator::class,
            'wikidata' => WikidataService::class,
            'links' => Links::class,
            'webMcp' => WebMcpService::class,
        ]);

        Craft::$app->getProjectConfig()
            ->onAdd('beacon.trackingScripts.{uid}', [Plugin::getInstance()->tracking, 'handleChangedScript'])
            ->onUpdate('beacon.trackingScripts.{uid}', [Plugin::getInstance()->tracking, 'handleChangedScript'])
            ->onRemove('beacon.trackingScripts.{uid}', [Plugin::getInstance()->tracking, 'handleDeletedScript']);

        Event::on(
            TrackingProviderRegistry::class,
            TrackingProviderRegistry::EVENT_REGISTER_PROVIDERS,
            static function(RegisterTrackingProvidersEvent $event): void {
                array_push(
                    $event->providers,
                    new GA4Provider(),
                    new GTMProvider(),
                    new FacebookPixelProvider(),
                    new MatomoProvider(),
                    new CustomScriptProvider(),
                );
            }
        );

        Event::on(
            Elements::class,
            Elements::EVENT_REGISTER_ELEMENT_TYPES,
            static function(RegisterComponentTypesEvent $event): void {
                array_push($event->types, AuthorElement::class, ShortLinkElement::class, RedirectElement::class);
            }
        );

        Event::on(
            View::class,
            View::EVENT_REGISTER_SITE_TEMPLATE_ROOTS,
            static function(\craft\events\RegisterTemplateRootsEvent $event): void {
                $event->roots['beacon'] = __DIR__ . '/templates';
            }
        );

        Event::on(
            self::class,
            self::EVENT_REGISTER_SITEMAP_URLS,
            static function(\anvildev\beacon\events\RegisterSitemapUrlsEvent $event): void {
                if (self::$plugin === null) {
                    return;
                }
                $settings = self::$plugin->settings->get();
                if (!$settings->authorPagesEnabled) {
                    return;
                }
                $authors = AuthorElement::find()
                    ->siteId($event->site->id)
                    ->status(null)
                    ->all();
                foreach ($authors as $author) {
                    $url = $author->getUrl();
                    if (!is_string($url) || $url === '') {
                        continue;
                    }
                    $event->pushUrl(
                        loc: $url,
                        lastmod: $author->dateUpdated?->format(DATE_ATOM),
                        changefreq: 'monthly',
                        priority: 0.4,
                    );
                }
            }
        );

        Event::on(
            Fields::class,
            Fields::EVENT_REGISTER_FIELD_TYPES,
            static function(RegisterComponentTypesEvent $event): void {
                array_push(
                    $event->types,
                    \anvildev\beacon\fields\BeaconSeoField::class,
                    \anvildev\beacon\fields\BeaconRedirectSourcesField::class,
                );
            }
        );

        Event::on(
            Dashboard::class,
            Dashboard::EVENT_REGISTER_WIDGET_TYPES,
            static function(RegisterComponentTypesEvent $event): void {
                array_push(
                    $event->types,
                    BotActivityWidget::class,
                    SitemapHealthWidget::class,
                    RedirectActivityWidget::class,
                    MarkdownCoverageWidget::class,
                    IndexNowActivityWidget::class,
                    GeoScoreWidget::class,
                    AiVisibilityWidget::class,
                    LinkGraphWidget::class,
                );
            }
        );

        Event::on(
            Entry::class,
            Entry::EVENT_REGISTER_TABLE_ATTRIBUTES,
            static function(RegisterElementTableAttributesEvent $event): void {
                $event->tableAttributes['beacon:geoScore'] = ['label' => Craft::t('beacon', 'geoScore.drillDown.geo.score.label')];
            },
        );
        Event::on(
            Entry::class,
            Entry::EVENT_DEFINE_ATTRIBUTE_HTML,
            static function(DefineAttributeHtmlEvent $event): void {
                if ($event->attribute !== 'beacon:geoScore') {
                    return;
                }
                /** @var Entry $entry */
                $entry = $event->sender;
                $score = Plugin::$plugin->geoScore->forElement((int) $entry->id, (int) $entry->siteId);
                if ($score === null) {
                    $event->html = '<span class="light">—</span>';
                    return;
                }
                $url = UrlHelper::cpUrl('beacon/geo-score/drill-down', [
                    'elementId' => $entry->id,
                    'siteId' => $entry->siteId,
                ]);
                $event->html = sprintf(
                    '<a href="%s" title="%s"><strong>%d</strong>/100</a>',
                    htmlspecialchars($url, ENT_QUOTES, 'UTF-8'),
                    htmlspecialchars(Craft::t('beacon', 'plugin.open.geo.score.drill.down'), ENT_QUOTES, 'UTF-8'),
                    $score->score,
                );
            },
        );
        Event::on(
            Entry::class,
            Entry::EVENT_REGISTER_SORT_OPTIONS,
            static function(RegisterElementSortOptionsEvent $event): void {
                $event->sortOptions[] = [
                    'label' => Craft::t('beacon', 'geoScore.drillDown.geo.score.label'),
                    'orderBy' => static function(int $dir) {
                        $direction = $dir === SORT_DESC ? 'DESC' : 'ASC';
                        $expr = '(SELECT [[score]] FROM {{%beacon_geo_score}} [[gs]] WHERE [[gs.elementId]] = [[elements.id]] LIMIT 1)';
                        return new \yii\db\Expression(sprintf('%s %s', $expr, $direction));
                    },
                    'attribute' => 'beacon:geoScore',
                ];
            },
        );

        Event::on(
            View::class,
            View::EVENT_BEFORE_RENDER_TEMPLATE,
            static function(TemplateEvent $event): void {
                if (!Craft::$app->getRequest()->getIsCpRequest()) {
                    return;
                }
                if (!str_starts_with((string) $event->template, 'beacon/')) {
                    return;
                }
                Craft::$app->getView()->registerAssetBundle(BeaconCpAsset::class);
            }
        );

        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            static function(RegisterUrlRulesEvent $event): void {
                $event->rules += [
                    'beacon' => 'beacon/dashboard/index',
                    'beacon/authors' => 'beacon/authors/index',
                    'beacon/authors/new' => 'beacon/authors/edit',
                    'beacon/authors/<authorId:\d+>' => 'beacon/authors/edit',
                    'beacon/redirects' => 'beacon/redirects/index',
                    'beacon/redirects/new' => 'beacon/redirects/edit',
                    'beacon/redirects/import' => 'beacon/redirects/import-form',
                    'beacon/redirects/export' => 'beacon/redirects/export',
                    'beacon/redirects/404s' => 'beacon/redirect-404s/index',
                    'beacon/redirects/404s/bulk' => 'beacon/redirect-404s/bulk',
                    'beacon/redirects/<redirectId:\d+>' => 'beacon/redirects/edit',
                    'beacon/short-links' => 'beacon/short-links/index',
                    'beacon/short-links/new' => 'beacon/short-links/edit',
                    'beacon/short-links/<shortLinkId:\d+>' => 'beacon/short-links/edit',
                    'beacon/schemas' => 'beacon/schemas/index',
                    'beacon/schemas/new' => 'beacon/schemas/edit',
                    'beacon/schemas/<schemaId:\d+>' => 'beacon/schemas/edit',
                    'beacon/sitemap' => 'beacon/sitemap-settings/index',
                    'beacon/crawlers' => 'beacon/ai-crawlers/index',
                    'beacon/crawlers/ai-crawlers' => 'beacon/ai-crawlers/index',
                    'beacon/crawlers/ai-crawlers/rules/new' => 'beacon/ai-crawlers/edit-rule',
                    'beacon/crawlers/ai-crawlers/rules/<ruleId:\d+>' => 'beacon/ai-crawlers/edit-rule',
                    'beacon/crawlers/ai-crawlers/bots/new' => 'beacon/ai-crawlers/edit-bot',
                    'beacon/crawlers/ai-crawlers/bots/<botId:\d+>' => 'beacon/ai-crawlers/edit-bot',
                    'beacon/crawlers/llms-txt' => 'beacon/llms-settings/index',
                    'beacon/crawlers/robots' => 'beacon/robots-settings/index',
                    'beacon/crawlers/humans-txt' => 'beacon/humans-settings/index',
                    'beacon/crawlers/ads-txt' => 'beacon/ads-settings/index',
                    'beacon/crawlers/webmcp' => 'beacon/web-mcp-settings/index',
                    'beacon/tracking' => 'beacon/tracking/index',
                    'beacon/tracking/new' => 'beacon/tracking/edit',
                    'beacon/tracking/<uid:[\w-]+>' => 'beacon/tracking/edit',
                    'beacon/settings' => 'beacon/settings/index',
                    'beacon/settings/<tab:\w+>' => 'beacon/settings/section',
                    'beacon/geo-score/drill-down' => 'beacon/geo-score/drill-down',
                    'beacon/ai-visibility' => 'beacon/ai-visibility/index',
                    'beacon/mcp-tokens' => 'beacon/mcp-tokens/index',
                    'beacon/links' => 'beacon/links/index',
                    'beacon/links/orphans' => 'beacon/links/orphans',
                    'beacon/links/link-map' => 'beacon/links/link-map',
                    'beacon/links/link-detail' => 'beacon/links/link-detail',
                    'beacon/links/suggestions' => 'beacon/links/suggestions',
                    'beacon/links/click-depth' => 'beacon/links/click-depth',
                    'beacon/links/broken-links' => 'beacon/links/broken-links',
                    'beacon/links/anchor-text' => 'beacon/links/anchor-text',
                    'beacon/links/external-links' => 'beacon/links/external-links',
                    'beacon/links/settings' => 'beacon/link-settings/index',
                ];
            }
        );

        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_SITE_URL_RULES,
            function(RegisterUrlRulesEvent $event): void {
                $event->rules += [
                    'sitemap-<part:\d+>.xml' => 'beacon/sitemap/part',
                    'sitemap.xml' => 'beacon/sitemap/index',
                    'sitemap-news.xml' => 'beacon/extra-sitemaps/news',
                    'sitemap-images.xml' => 'beacon/extra-sitemaps/images',
                    'sitemap-videos.xml' => 'beacon/extra-sitemaps/videos',
                    'robots.txt' => 'beacon/robots/index',
                    'llms.txt' => 'beacon/llms-txt/index',
                    'llms-full.txt' => 'beacon/llms-txt/full',
                    '.well-known/llms.txt' => 'beacon/llms-txt/index',
                    '.well-known/llms-full.txt' => 'beacon/llms-txt/full',
                    '.well-known/tdmrep.json' => 'beacon/tdm-rep/index',
                    'humans.txt' => 'beacon/humans-txt/index',
                    'ads.txt' => 'beacon/ads-txt/index',
                    'webmcp.js' => 'beacon/web-mcp/index',
                    'beacon/webmcp/search' => 'beacon/web-mcp/search',
                    'beacon/webmcp/page' => 'beacon/web-mcp/page',
                    'beacon/webmcp/sections' => 'beacon/web-mcp/sections',
                    'geo/export' => 'beacon/geo-export/index',
                    'beacon/mcp' => 'beacon/mcp/index',
                    'beacon/schemamap.json' => 'beacon/schemamap/index',
                    '<key:[a-zA-Z0-9-]{8,128}>.txt' => 'beacon/index-now-key/file',
                    'feed/<section:[\w-]+>.json' => 'beacon/feed/json',
                    'feed/<section:[\w-]+>.atom' => 'beacon/feed/atom',
                ];
                if (self::$plugin->settings->get()->geoMarkdownMdSuffixEnabled) {
                    $event->rules['<uri:.+>.md'] = 'beacon/geo-export/md';
                }
                // One exact route per registered handle, so unregistered
                // `sitemap-*.xml` paths still reach the site's own templates.
                // Only sitemap requests fire the event, not every page view.
                $request = Craft::$app->getRequest();
                $path = $request instanceof \craft\web\Request ? $request->getPathInfo() : '';
                if (str_starts_with($path, 'sitemap-') && str_ends_with($path, '.xml')) {
                    $customHandles = array_keys($this->sitemap->customSitemaps(Craft::$app->getSites()->getCurrentSite()));
                    if ($customHandles !== []) {
                        $event->rules['sitemap-<handle:' . implode('|', $customHandles) . '>.xml'] = 'beacon/sitemap/custom';
                    }
                }
            }
        );

        if (Craft::$app->getPlugins()->isPluginInstalled('commerce')) {
            CommerceIntegration::register();
        }

        Event::on(
            CraftVariable::class,
            CraftVariable::EVENT_INIT,
            static function(Event $event): void {
                /** @var CraftVariable $variable */
                $variable = $event->sender;
                $variable->set('beacon', \anvildev\beacon\variables\BeaconVariable::class);
            }
        );

        if (Craft::$app instanceof WebApplication) {
            GeoMarkdownNegotiator::attach();
        }

        Craft::$app->getView()->registerTwigExtension(new GeoMarkdownExtension());

        Event::on(
            Gql::class,
            Gql::EVENT_REGISTER_GQL_TYPES,
            static function(RegisterGqlTypesEvent $event): void {
                array_push(
                    $event->types,
                    SeoMetaType::class,
                    AlternateLinkType::class,
                    BreadcrumbItemType::class,
                    OpenGraphType::class,
                    TwitterCardType::class,
                    SchemaNodeType::class,
                    SchemaArticleType::class,
                    SchemaProductType::class,
                    SchemaBreadcrumbListType::class,
                    SchemaListItemType::class,
                    BeaconRedirectType::class,
                    BeaconRedirect404Type::class,
                    BeaconResolvedRedirectType::class,
                    BeaconTrack404PayloadType::class,
                    BeaconPublicFilesType::class,
                    BeaconShortLinkType::class,
                );
            }
        );

        Event::on(
            Gql::class,
            Gql::EVENT_REGISTER_GQL_QUERIES,
            static function(RegisterGqlQueriesEvent $event): void {
                $event->queries = array_merge(
                    $event->queries,
                    BeaconRedirectQueries::getQueries(),
                    BeaconPublicFilesQueries::getQueries(),
                );
            },
        );

        Event::on(
            Gql::class,
            Gql::EVENT_REGISTER_GQL_MUTATIONS,
            static function(RegisterGqlMutationsEvent $event): void {
                $event->mutations = array_merge($event->mutations, BeaconRedirectMutations::getMutations());
            },
        );

        Event::on(
            Gql::class,
            Gql::EVENT_REGISTER_GQL_SCHEMA_COMPONENTS,
            static function(RegisterGqlSchemaComponentsEvent $event): void {
                $event->queries[Craft::t('beacon', 'plugin.redirects')] = [
                    'beaconRedirects:read' => ['label' => Craft::t('beacon', 'plugin.query.redirects')],
                ];
                $event->queries[Craft::t('beacon', 'plugin.404.log')] = [
                    'beaconRedirect404s:read' => ['label' => Craft::t('beacon', 'plugin.query.404.log')],
                ];
                $event->queries[Craft::t('beacon', 'plugin.short.links')] = [
                    'beaconShortLinks:read' => ['label' => Craft::t('beacon', 'plugin.query.short.links')],
                ];
                $event->queries[Craft::t('beacon', 'plugin.geo.score')] = [
                    'beaconGeoScore:read' => ['label' => Craft::t('beacon', 'plugin.read.geo.content.score')],
                ];
                $event->queries[Craft::t('beacon', 'plugin.public.files')] = [
                    'beaconPublicFiles:read' => ['label' => Craft::t('beacon', 'plugin.query.public.files')],
                ];
                $event->mutations[Craft::t('beacon', 'plugin.404.log')] = [
                    'beaconRedirect404s:log' => ['label' => Craft::t('beacon', 'plugin.log.404.and.redirect.hits')],
                ];
            },
        );

        Event::on(
            TypeManager::class,
            TypeManager::EVENT_DEFINE_GQL_TYPE_FIELDS,
            static function(DefineGqlTypeFieldsEvent $event): void {
                if ($event->typeName !== 'EntryInterface') {
                    return;
                }
                $event->fields['beacon'] = [
                    'name' => 'beacon',
                    'type' => SeoMetaType::getType(),
                    'description' => 'SEO meta + JSON-LD via Beacon',
                    'resolve' => fn($source) => $source instanceof Entry
                        ? EntryBeaconResolver::resolve($source)
                        : null,
                ];
            }
        );

        Event::on(
            Entry::class,
            Element::EVENT_AFTER_SAVE,
            function(ModelEvent $event): void {
                $entry = $event->sender;
                if (!$entry instanceof Entry) {
                    return;
                }
                $sectionHandle = $entry->getSection()?->handle;
                if ($sectionHandle === null) {
                    return;
                }
                self::$plugin->renderCache->invalidateForSection($sectionHandle);
                if ((int) $entry->id > 0) {
                    self::$plugin->geoMarkdownStore->clear((int) $entry->siteId, (int) $entry->id);
                }
            }
        );

        Event::on(
            Entry::class,
            Element::EVENT_AFTER_DELETE,
            function(Event $event): void {
                $entry = $event->sender;
                if (!$entry instanceof Entry) {
                    return;
                }
                $sectionHandle = $entry->getSection()?->handle;
                if ($sectionHandle === null) {
                    return;
                }
                self::$plugin->renderCache->invalidateForSection($sectionHandle);
                if ((int) $entry->id > 0) {
                    self::$plugin->geoMarkdownStore->clear(null, (int) $entry->id);
                }
            }
        );

        // Links: queue (re)indexing on save, with a short dedup window so a
        // single editor save doesn't enqueue duplicate jobs.
        Event::on(
            Entry::class,
            Element::EVENT_AFTER_SAVE,
            static function(ModelEvent $event): void {
                $entry = $event->sender;
                if (!$entry instanceof Entry || !$entry->id || $entry->getIsDraft() || $entry->getIsRevision() || $entry->propagating) {
                    return;
                }
                if (!self::$plugin->links->isEnabled() || !self::$plugin->links->getSettings()->indexOnSave) {
                    return;
                }
                $cacheKey = "beacon:linkIndexPending:{$entry->id}:{$entry->siteId}";
                if (Craft::$app->getCache()->get($cacheKey)) {
                    return;
                }
                Craft::$app->getCache()->set($cacheKey, true, 10);
                Craft::$app->getQueue()->push(new LinkIndexEntryJob([
                    'entryId' => (int) $entry->id,
                    'siteId' => (int) $entry->siteId,
                ]));
            }
        );

        // Links: purge the entry's index/links/suggestions when it's deleted.
        Event::on(
            Entry::class,
            Element::EVENT_AFTER_DELETE,
            static function(Event $event): void {
                $entry = $event->sender;
                if (!$entry instanceof Entry || !$entry->id || $entry->getIsDraft() || $entry->getIsRevision()) {
                    return;
                }
                self::$plugin->links->index->deleteByElementId((int) $entry->id);
                self::$plugin->links->linkScan->deleteByElementId((int) $entry->id);
                self::$plugin->links->suggestions->deleteByElementId((int) $entry->id);
                self::$plugin->links->reports->invalidateCache();
            }
        );

        // Links: render the internal-link suggestions panel in the entry sidebar.
        Event::on(
            Entry::class,
            Entry::EVENT_DEFINE_SIDEBAR_HTML,
            static function(DefineHtmlEvent $event): void {
                if (!self::$plugin->links->isEnabled() || !self::$plugin->links->getSettings()->showSidebarSuggestions) {
                    return;
                }
                $entry = $event->sender;
                if (!$entry instanceof Entry || $entry->id === null || $entry->getIsDraft() || $entry->getIsRevision() || $entry->ownerId !== null) {
                    return;
                }
                $event->html .= Craft::$app->getView()->renderTemplate('beacon/links/_sidebar', [
                    'entryId' => $entry->id,
                    'siteId' => $entry->siteId,
                ]);
            }
        );

        // Must run before EVENT_AFTER_SAVE to stash the old URI so the post-save
        // handler can create an automatic redirect when it changes.
        Event::on(
            Entry::class,
            Element::EVENT_BEFORE_SAVE,
            function(ModelEvent $event): void {
                $entry = $event->sender;
                if (!$entry instanceof Entry || !$entry->id || $entry->getIsDraft()) {
                    return;
                }
                $existing = Entry::find()->id($entry->id)->siteId($entry->siteId)->status(null)->one();
                if ($existing instanceof Entry && $existing->uri) {
                    self::$plugin->redirects->stashOldUri($entry->id, '/' . $existing->uri, (int) $entry->siteId);
                }
            }
        );

        Event::on(
            Entry::class,
            Element::EVENT_AFTER_SAVE,
            function(ModelEvent $event): void {
                $entry = $event->sender;
                if (!$entry instanceof Entry || !$entry->id) {
                    return;
                }
                $oldUri = self::$plugin->redirects->popOldUri($entry->id, (int) $entry->siteId);
                $newUri = $entry->uri ? '/' . $entry->uri : null;
                if ($oldUri && $newUri && $oldUri !== $newUri) {
                    self::$plugin->redirects->createAutoRedirect(
                        siteId: $entry->siteId,
                        source: $oldUri,
                        target: $newUri,
                    );
                }
            }
        );

        Event::on(
            Entry::class,
            Element::EVENT_AFTER_SAVE,
            static function(ModelEvent $event): void {
                $settings = self::$plugin->settings->get();
                if (!$settings->geoScoreEnabled) {
                    return;
                }
                $entry = $event->sender;
                if (!$entry instanceof Entry || !$entry->id || $entry->getIsDraft() || $entry->getIsRevision()) {
                    return;
                }
                if (!GeoScoreScope::sectionInScope($entry->getSection()?->handle, $settings->geoScoreSectionAllowlist)) {
                    return;
                }
                // Buffered, not pushed: a single request that saves the same
                // entry more than once (propagation, bulk actions, resaves)
                // should cost one recompute, and bulk edits should not push a
                // job per element. Drained on EVENT_AFTER_REQUEST below.
                self::$plugin->geoScore->queueRecompute((int) $entry->id, (int) $entry->siteId);
            }
        );

        Event::on(
            Entry::class,
            Element::EVENT_AFTER_SAVE,
            function(ModelEvent $event): void {
                if (!self::$plugin->settings->get()->indexNowEnabled) {
                    return;
                }
                $entry = $event->sender;
                if (!$entry instanceof Entry) {
                    return;
                }
                $url = $entry->getUrl();
                if (is_string($url) && $url !== '' && (int) $entry->siteId > 0) {
                    $dedupeKey = sprintf('beacon-indexnow-dedupe:%d:%s', (int) $entry->siteId, hash('sha256', $url));
                    $cache = Craft::$app->getCache();
                    if ($cache->get($dedupeKey) !== false) {
                        return;
                    }
                    $cache->set($dedupeKey, 1, 60);
                }
                try {
                    self::$plugin->indexNow->queueForEntry($entry);
                } catch (\Throwable $e) {
                    Craft::warning('IndexNow listener: ' . $e->getMessage(), 'beacon');
                }
            }
        );

        // Craft 6 does not trigger EVENT_BEFORE_REQUEST; the RequestHandled
        // listener below logs bot visits there instead.
        $isLaravelRequest = class_exists(\Illuminate\Foundation\Http\Events\RequestHandled::class);
        if (!$isLaravelRequest) {
            Event::on(
                WebApplication::class,
                WebApplication::EVENT_BEFORE_REQUEST,
                static function(): void {
                    self::logBotVisit();
                }
            );
        }

        // Merge two Gc::EVENT_RUN handlers to avoid separate event-listener overhead.
        Event::on(
            Gc::class,
            Gc::EVENT_RUN,
            static function(): void {
                $settings = self::$plugin->settings->get();
                self::$plugin->botLog->gc($settings->botLogRetentionDays);
                self::$plugin->redirect404Log->prune($settings->log404RetentionDays);
                self::$plugin->aiVisibility->gc($settings->aiVisibilityResultRetentionDays);
            }
        );

        // Redirect sort-order must be re-synced after any structural move (drag-reorder).
        // Both INSERT and UPDATE fire because Craft may emit either when reordering.
        $resyncRedirectOrder = static function(MoveElementEvent $event): void {
            if ($event->element instanceof RedirectElement) {
                self::$plugin->redirects->markSortResyncPending();
            }
        };
        Event::on(Structures::class, Structures::EVENT_AFTER_UPDATE_ELEMENT, $resyncRedirectOrder);
        Event::on(Structures::class, Structures::EVENT_AFTER_INSERT_ELEMENT, $resyncRedirectOrder);

        Craft::$app->on(\yii\base\Application::EVENT_AFTER_REQUEST, static function(): void {
            self::$plugin->redirects->flushSortResync();
            self::$plugin->geoScore->flushPendingRecomputes();
        });

        // A `queue/listen` worker runs for days, so the after-request event is
        // no use to a job that saves entries: the buffered rescoring targets
        // would sit in memory until the worker was restarted. Drain after every
        // job instead.
        Event::on(
            \yii\queue\Queue::class,
            \yii\queue\Queue::EVENT_AFTER_EXEC,
            static function(): void {
                self::$plugin->geoScore->flushPendingRecomputes();
            }
        );

        Event::on(
            \craft\web\Response::class,
            \craft\web\Response::EVENT_BEFORE_SEND,
            function(\yii\base\Event $event): void {
                $response = $event->sender;
                if (!$response instanceof \craft\web\Response || $response->getStatusCode() !== 404) {
                    return;
                }
                $override = $this->missingRouteOverride();
                if ($override === null) {
                    return;
                }
                $response->setStatusCode($override['status']);
                if ($override['location'] !== null) {
                    $response->headers->set('Location', $override['location']);
                }
                $response->content = '';
                $response->data = null;
                $response->stream = null;
            }
        );

        // Craft 6 answers front-end requests with Laravel responses. The Yii
        // EVENT_BEFORE_SEND and EVENT_AFTER_SEND listeners never run for them,
        // so redirects and short links would stay 404 and the buffered hits,
        // 404 rows and bot visits would never be saved. RequestHandled still
        // sees every response before it is sent.
        if ($isLaravelRequest) {
            LaravelEvent::listen(
                \Illuminate\Foundation\Http\Events\RequestHandled::class,
                function(\Illuminate\Foundation\Http\Events\RequestHandled $event): void {
                    self::logBotVisit();
                    $response = $event->response;
                    if ($response instanceof \Symfony\Component\HttpFoundation\Response && $response->getStatusCode() === 404) {
                        $override = $this->missingRouteOverride();
                        if ($override !== null) {
                            $response->setStatusCode($override['status']);
                            if ($override['location'] !== null) {
                                $response->headers->set('Location', $override['location']);
                            }
                            $response->setContent('');
                        }
                    }
                    self::$plugin->redirects->flushHits();
                    self::$plugin->redirect404Log->flush();
                    self::$plugin->botLog->flush();
                }
            );
        }

        Event::on(
            \craft\web\Response::class,
            \craft\web\Response::EVENT_AFTER_SEND,
            static function(): void {
                self::$plugin->redirects->flushHits();
                self::$plugin->redirect404Log->flush();
                self::$plugin->botLog->flush();
            },
        );

        Event::on(
            Cp::class,
            Cp::EVENT_REGISTER_ALERTS,
            static function(RegisterCpAlertsEvent $event): void {
                $env = EnvironmentMapper::resolveActive();
                if ($env === Environment::Production || $env === Environment::Dev) {
                    return;
                }
                $path = trim(Http::request()->getPathInfo(), '/');
                if ($path !== 'beacon') {
                    return;
                }
                $event->alerts[] = Craft::t(
                    'beacon',
                    'Beacon is emitting <code>noindex</code> on every front-end page because the resolved environment is not <code>production</code>. Set <code>CRAFT_ENVIRONMENT=production</code> to publish indexable pages.',
                );
            },
        );

        Event::on(
            Entry::class,
            Element::EVENT_REGISTER_PREVIEW_TARGETS,
            static function(RegisterPreviewTargetsEvent $event): void {
                $entry = $event->sender;
                if (!$entry instanceof Entry) {
                    return;
                }
                // A draft previews the export of its live entry (see markdownUrl()).
                $url = self::$plugin->geoMarkdownExport->markdownUrl($entry);
                if ($url === null) {
                    return;
                }
                $event->previewTargets[] = [
                    'label' => Craft::t('beacon', 'plugin.geo.markdown'),
                    'url' => $url,
                ];
            }
        );

        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            static function(RegisterUserPermissionsEvent $event): void {
                $event->permissions[] = [
                    'heading' => Craft::t('beacon', 'nav.beacon'),
                    'permissions' => BeaconPermissions::definitions(),
                ];
            }
        );

        Event::on(
            Sites::class,
            Sites::EVENT_AFTER_SAVE_SITE,
            function(SiteEvent $event): void {
                if ($event->isNew && $event->site->id !== null) {
                    self::$plugin->siteSettings->seedDefaultsForSite($event->site->id);
                }
            }
        );
    }

    /**
     * @return array{label: string, url?: string, subnav: array<string, array{label: string, url: string}>}
     */
    public function getCpNavItem(): ?array
    {
        $item = parent::getCpNavItem();
        $item['label'] = 'Beacon';

        $allItems = [
            'dashboard' => ['perm' => BeaconPermissions::VIEW_DASHBOARD, 'label' => 'Dashboard', 'url' => 'beacon'],
            'authors' => ['perm' => BeaconPermissions::EDIT_AUTHORS, 'label' => 'Authors', 'url' => 'beacon/authors'],
            'redirects' => ['perm' => BeaconPermissions::EDIT_REDIRECTS, 'label' => 'Redirects', 'url' => 'beacon/redirects'],
            'shortLinks' => ['perm' => BeaconPermissions::EDIT_SHORT_LINKS, 'label' => Craft::t('beacon', 'nav.shortLinks'), 'url' => 'beacon/short-links'],
            'schemas' => ['perm' => BeaconPermissions::EDIT_SCHEMAS, 'label' => 'Schemas', 'url' => 'beacon/schemas'],
            'links' => ['perm' => BeaconPermissions::VIEW_LINKS, 'label' => Craft::t('beacon', 'nav.links'), 'url' => 'beacon/links'],
            'sitemap' => ['perm' => BeaconPermissions::EDIT_SITEMAP, 'label' => 'Sitemap', 'url' => 'beacon/sitemap'],
            'tracking' => ['perm' => BeaconPermissions::EDIT_TRACKING, 'label' => Craft::t('beacon', 'nav.tracking'), 'url' => 'beacon/tracking'],
            'crawlers' => ['perm' => BeaconPermissions::EDIT_CRAWLERS, 'label' => Craft::t('beacon', 'nav.crawlers'), 'url' => 'beacon/crawlers'],
            'aiVisibility' => ['perm' => BeaconPermissions::EDIT_AI_VISIBILITY, 'label' => Craft::t('beacon', 'nav.aiVisibility'), 'url' => 'beacon/ai-visibility'],
            'settings' => ['perm' => BeaconPermissions::EDIT_SETTINGS, 'label' => 'Settings', 'url' => 'beacon/settings'],
        ];

        $subnav = [];
        $isAdmin = Craft::$app->getUser()->getIsAdmin();
        foreach ($allItems as $key => $row) {
            if ($isAdmin || BeaconPermissions::userCan($row['perm'])) {
                $subnav[$key] = ['label' => $row['label'], 'url' => $row['url']];
            }
        }
        $item['subnav'] = $subnav;
        return $item;
    }

    /**
     * Maps the legacy `craft\elements\Asset` class to Craft 6's AssetPolicy.
     *
     * On Craft 6, `craft\elements\Asset::find()` (used by
     * {@see \anvildev\beacon\helpers\Assets::findById()}) returns the
     * yii2-adapter's legacy subclass of `CraftCms\Cms\Asset\Elements\Asset`.
     * The adapter registers no policy for that subclass, so Laravel's Gate
     * falls back to the first registered parent policy, the generic
     * ElementPolicy. That policy has no `replaceFile` ability, which the asset
     * chip's action menu asks for: the ads.txt screen failed with a 500 as
     * soon as an ads.txt asset was selected. Asset `canView()` checks also went
     * through ElementPolicy instead of AssetPolicy. The guards keep Craft 5
     * unchanged and step aside once the adapter (or another plugin) maps the
     * class itself.
     */
    private function registerLegacyAssetPolicy(): void
    {
        if (!class_exists(AssetPolicy::class)) {
            return;
        }

        if (isset(Gate::policies()[Asset::class])) {
            return;
        }

        Gate::policy(Asset::class, AssetPolicy::class);
    }

    /**
     * Registers Beacon's existing MCP operations with Craft's server (5.12+).
     * The plugin's own HTTP endpoint is unchanged. Older Craft has no Mcp
     * service, so the guard leaves those installs alone.
     */
    private function registerCraftMcp(): void
    {
        // Craft 6 replaced the whole registration mechanism, not just the
        // namespace: craft\services\Mcp doesn't exist at all (class_exists()
        // on it is false, not a fatal — it just means this guard needs
        // checking first), and a plugin registers its tool types by calling
        // register(...$types) on a container-resolved singleton instead of
        // listening for an event. The admin-instructions hook kept the same
        // shape but also switched mechanism: it's a real Laravel event now,
        // dispatched through the global event() helper, not a Yii one.
        if (class_exists(CapabilityRegistry::class)) {
            app(CapabilityRegistry::class)->register(
                \anvildev\beacon\mcp\CraftTools::class,
            );

            LaravelEvent::listen(
                NativeCollectingAdminInstructions::class,
                static function(NativeCollectingAdminInstructions $event): void {
                    $event->instructions[] = 'Use the beacon_* tools to read entry SEO and GEO scores, list redirects and 404s, and read llms.txt. Writes create or delete redirects, edit one entry’s meta, recompute a GEO score, or submit a URL to IndexNow.';
                },
            );

            return;
        }

        if (!class_exists(\craft\services\Mcp::class)) {
            return;
        }

        Event::on(
            \craft\services\Mcp::class,
            \craft\services\Mcp::EVENT_REGISTER_CAPABILITY_TYPES,
            static function(RegisterComponentTypesEvent $event): void {
                $event->types[] = \anvildev\beacon\mcp\CraftTools::class;
            },
        );

        if (!class_exists(\craft\mcp\AdminInstructions::class)) {
            return;
        }

        Event::on(
            \craft\mcp\AdminInstructions::class,
            \craft\mcp\AdminInstructions::EVENT_COLLECT_INSTRUCTIONS,
            static function(\craft\mcp\events\CollectingAdminInstructions $event): void {
                $event->instructions[] = 'Use the beacon_* tools to read entry SEO and GEO scores, list redirects and 404s, and read llms.txt. Writes create or delete redirects, edit one entry’s meta, recompute a GEO score, or submit a URL to IndexNow.';
            },
        );
    }

    /**
     * Buffers a bot-log row when a known bot requests a front-end page.
     * The row is written when the response is sent.
     */
    private static function logBotVisit(): void
    {
        $request = Craft::$app->getRequest();
        if (!$request instanceof \craft\web\Request) {
            return;
        }
        if ($request->getIsCpRequest() || $request->getIsActionRequest()) {
            return;
        }
        self::$plugin->botLog->logIfBot(
            $request->getUserAgent() ?? '',
            $request->getUrl(),
            Craft::$app->getSites()->getCurrentSite()->id,
        );
    }

    /**
     * Turns a front-end 404 into a redirect or short-link response.
     *
     * Called from both the Craft 5 Yii response event and Craft 6's
     * RequestHandled listener. The flag keeps a request that trips both
     * from counting the hit twice.
     *
     * @return array{status: int, location: ?string}|null
     */
    private function missingRouteOverride(): ?array
    {
        if ($this->missingRouteHandled) {
            return null;
        }

        $request = Craft::$app->getRequest();
        if (!$request instanceof \craft\web\Request) {
            return null;
        }
        if ($request->getIsCpRequest() || $request->getIsActionRequest()) {
            return null;
        }

        $this->missingRouteHandled = true;

        try {
            $uri = '/' . trim($request->getPathInfo(), '/');
            $qs = $request->getQueryStringWithoutPath();
            if ($qs !== '') {
                $uri .= '?' . $qs;
            }
            $siteId = Craft::$app->getSites()->getCurrentSite()->id;
            $redirect = self::$plugin->redirects->findRedirect($siteId, $uri);
            if ($redirect !== null) {
                self::$plugin->redirects->bufferHit($redirect->id);
                return ['status' => $redirect->statusCode, 'location' => $redirect->resolvedTarget];
            }

            // The anyExist() gate short-circuits before the throttle rather
            // than after it: on a site with no short links there is no slug
            // space to enumerate, so there is nothing for the rate limiter
            // to protect and its mutex round-trips are pure overhead on
            // every 404.
            $slug = ltrim($request->getPathInfo(), '/');
            if ($slug !== '' && self::$plugin->shortLinks->anyExist()) {
                try {
                    self::$plugin->geoExportThrottle->enforce('short_link_resolve', 120);
                } catch (\Throwable $e) {
                    $limited = ($e instanceof \yii\web\HttpException && $e->statusCode === 429)
                        || (is_a($e, \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface::class, false) && $e->getStatusCode() === 429);
                    if ($limited) {
                        return ['status' => 429, 'location' => null];
                    }
                    throw $e;
                }
                $shortLink = self::$plugin->shortLinks->findBySlug($siteId, $slug);
                if ($shortLink !== null) {
                    self::$plugin->shortLinks->recordClick($shortLink->id);
                    return ['status' => $shortLink->statusCode, 'location' => $shortLink->destination];
                }
            }
            if (self::$plugin->settings->get()->log404s) {
                self::$plugin->redirect404Log->record(
                    $siteId,
                    $uri,
                    (string) ($request->getUserAgent() ?? ''),
                    $request->getReferrer(),
                );
            }
        } catch (\Throwable $e) {
            Craft::warning('Beacon: 404 redirect handler failed: ' . $e->getMessage(), 'beacon');
        }

        return null;
    }
}
