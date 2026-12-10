<?php

namespace anvildev\beacon\services;

use anvildev\beacon\enums\RenderCacheType;
use anvildev\beacon\helpers\Db;
use anvildev\beacon\helpers\EntryTypeMetaMapping;
use anvildev\beacon\helpers\Json;
use anvildev\beacon\helpers\RecordCache;
use anvildev\beacon\models\Settings;
use anvildev\beacon\Plugin;
use anvildev\beacon\records\SettingsRecord;
use Craft;
use Throwable;
use yii\base\Component;

/**
 * @phpstan-import-type MappingMap from EntryTypeMetaMapping
 */
class SettingsService extends Component
{
    private ?Settings $cached = null;

    /**
     * Global settings that render-cached outputs read, and the output that reads each.
     *
     * @var array<string, RenderCacheType>
     */
    private const RENDER_CACHE_INPUTS = [
        'entryTypeMetaDefaults' => RenderCacheType::LlmsTxt,
        'organizationName' => RenderCacheType::Schemamap,
        'organizationLogoAssetId' => RenderCacheType::Schemamap,
        'identityType' => RenderCacheType::Schemamap,
        'identityAdvanced' => RenderCacheType::Schemamap,
        'socialProfiles' => RenderCacheType::Schemamap,
    ];

    /**
     * Power-user knobs that admins set via `config/beacon.php` rather than
     * the CP. Lookups follow: config-file value > DB value > Settings model
     * default. Listed here so the layering is auditable in one place.
     *
     * @var list<string>
     */
    private const CONFIG_FILE_OVERRIDES = [
        'botLogRetentionDays',
        'metaCacheDuration',
        'geoMarkdownBodyFieldHandle',
        'geoMarkdownExcerptLength',
        'geoMarkdownFrontMatterDefaults',
        'geoMarkdownSectionAllowlist',
        'geoMarkdownFullPageRender',
        'geoMarkdownExcludedClasses',
        'geoScoreSectionAllowlist',
        'geoScoreContentRenderMode',
        'geoScoreFactDensityTarget',
        'geoScoreAuthorityDomainOverrides',
        'socialImageTransform',
        'hreflangEnabled',
        'hreflangXDefaultSiteHandle',
        'indexNowEnabled',
        'log404s',
        'log404RetentionDays',
        'staleThresholdDays',
        'seoFieldLiteMode',
        // AI provider config — secret key + model belong in config/beacon.php in prod.
        'aiApiKey',
        'aiBaseUrl',
        'aiModel',
        'aiProvider',
        // AI-visibility operational knobs.
        'aiVisibilityEngines',
        'aiVisibilityCompetitorDomains',
        'aiVisibilityMaxPerRun',
        'aiVisibilityResultRetentionDays',
        'aiVisibilityCadence',
    ];

    /**
     * Returns the plugin's global settings, memoized for the request. When no
     * settings row exists yet, returns defaults with config-file overrides applied.
     */
    public function get(): Settings
    {
        if ($this->cached !== null) {
            return $this->cached;
        }

        // Only the database-derived settings are cached. `config/beacon.php`
        // can change without any DB write, so overrides are layered on at read
        // time rather than baked into the cached value — otherwise a config
        // edit would not take effect until some unrelated settings save
        // happened to invalidate the tag. The clone protects the cached
        // instance from `applyConfigFileOverrides()`, which mutates.
        $fromDb = RecordCache::remember(
            'settings.record',
            [SettingsRecord::CACHE_TAG],
            fn(): Settings => $this->buildForCache(),
        );

        $settings = clone $fromDb;
        $settings->aiApiKey = $this->decryptApiKey($settings->aiApiKey);

        return $this->cached = $this->applyConfigFileOverrides($settings);
    }

    /**
     * Hydrates the settings model for storage in the cross-request cache.
     *
     * The cache is Craft's default `FileCache`, i.e. `storage/runtime/cache` on
     * disk — a directory that ends up in support bundles, dev-to-local syncs
     * and image snapshots. The AI provider key has no business being written
     * there in the clear, so it is encrypted with the app's security key (which
     * lives in `.env`, not in `storage/`) and decrypted on read.
     */
    private function buildForCache(): Settings
    {
        $settings = $this->buildFromRecord();
        $settings->aiApiKey = $this->encryptApiKey($settings->aiApiKey);

        return $settings;
    }

    /**
     * Stands in for the key in the cached payload when it could not be
     * encrypted — an install with no `securityKey` configured. Reading it back
     * costs a query, which is the right trade for never writing the key out in
     * the clear.
     */
    private const API_KEY_WITHHELD = "\0beacon:withheld";

    private function encryptApiKey(?string $key): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }

        try {
            return base64_encode(Craft::$app->getSecurity()->encryptByKey($key));
        } catch (\Throwable) {
            return self::API_KEY_WITHHELD;
        }
    }

    private function decryptApiKey(?string $key): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }

        if ($key === self::API_KEY_WITHHELD) {
            return $this->readApiKeyFromDb();
        }

        $raw = base64_decode($key, true);
        if ($raw === false) {
            return null;
        }

        try {
            $decrypted = Craft::$app->getSecurity()->decryptByKey($raw);
        } catch (\Throwable) {
            // Rotated security key, or a payload cached by an older version.
            return null;
        }

        return $decrypted !== false && $decrypted !== '' ? $decrypted : null;
    }

    private function readApiKeyFromDb(): ?string
    {
        $key = SettingsRecord::find()
            ->select(['aiApiKey'])
            ->where(['id' => 1])
            ->scalar();

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * Hydrates the settings model from its database row, before any
     * config-file overrides are applied.
     */
    private function buildFromRecord(): Settings
    {
        $record = SettingsRecord::findOne(1);
        if ($record === null) {
            return new Settings();
        }

        return new Settings(
            titleTemplate: (string) $record->titleTemplate,
            autoCanonicalEnabled: (bool) ($record->autoCanonicalEnabled ?? false),
            descriptionTemplate: is_string($record->descriptionTemplate) ? $record->descriptionTemplate : '',
            organizationName: $record->organizationName,
            organizationLogoAssetId: $record->organizationLogoAssetId !== null ? (int) $record->organizationLogoAssetId : null,
            organizationImageAssetId: $record->organizationImageAssetId !== null ? (int) $record->organizationImageAssetId : null,
            socialProfiles: $this->decodeSocialProfiles($record->socialProfiles ?? null),
            identityType: $this->normalizeIdentityType($record->identityType ?? null),
            identityAdvanced: $this->decodeIdentityAdvanced($record->identityAdvanced ?? null),
            sectionSeoDefaults: $this->decodeSectionSeoDefaults($record->sectionSeoDefaults),
            entryTypeMetaDefaults: $this->decodeEntryTypeMetaDefaults($record->entryTypeMetaDefaults ?? null),
            metaCacheDuration: $this->normalizeMetaCacheDuration($record->metaCacheDuration ?? null),
            staleThresholdDays: (int) $record->staleThresholdDays,
            botLogRetentionDays: (int) $record->botLogRetentionDays,
            // File-only setting (config/beacon.php); applyConfigFileOverrides() applies any override.
            socialImageTransform: 'beaconSocial',
            defaultSocialImageId: $record->defaultSocialImageId !== null ? (int) $record->defaultSocialImageId : null,
            hreflangEnabled: (bool) $record->hreflangEnabled,
            hreflangXDefaultSiteHandle: ($record->hreflangXDefaultSiteHandle !== null && $record->hreflangXDefaultSiteHandle !== '') ? (string) $record->hreflangXDefaultSiteHandle : null,
            geoMarkdownEnabled: (bool) $record->geoMarkdownEnabled,
            geoMarkdownBodyFieldHandle: (is_string($record->geoMarkdownBodyFieldHandle) && $record->geoMarkdownBodyFieldHandle !== '') ? $record->geoMarkdownBodyFieldHandle : 'body',
            geoMarkdownNegotiateAcceptHeader: (bool) $record->geoMarkdownNegotiateAcceptHeader,
            geoMarkdownMdSuffixEnabled: (bool) $record->geoMarkdownMdSuffixEnabled,
            geoMarkdownExcerptFallbackToDescription: (bool) ($record->geoMarkdownExcerptFallbackToDescription ?? true),
            geoMarkdownAutoServeBots: (bool) ($record->geoMarkdownAutoServeBots ?? true),
            geoProvenanceSchemaEnabled: (bool) ($record->geoProvenanceSchemaEnabled ?? true),
            robotsDirectivesEnabled: $this->decodeRobotsDirectivesEnabled($record->robotsDirectivesEnabled ?? null),
            indexNowEnabled: (bool) ($record->indexNowEnabled ?? false),
            authorPagesEnabled: (bool) $record->authorPagesEnabled,
            authorPagesUriPrefix: $this->normalizeAuthorPagesUriPrefix($record->authorPagesUriPrefix),
            geoScoreEnabled: (bool) $record->geoScoreEnabled,
            geoScorePillarWeights: $this->decodePillarWeights($record->geoScorePillarWeights),
            geoScoreClaimDetectionMode: (string) $record->geoScoreClaimDetectionMode,
            geoScoreFactDetectionMode: (string) $record->geoScoreFactDetectionMode,
            // File-only; not stored in DB. Default true (lite SEO field UI).
            seoFieldLiteMode: true,
            aiEnabled: (bool) ($record->aiEnabled ?? false),
            aiProvider: (is_string($record->aiProvider) && $record->aiProvider !== '') ? $record->aiProvider : 'anthropic',
            aiModel: (string) ($record->aiModel ?? ''),
            aiApiKey: ($record->aiApiKey !== null && $record->aiApiKey !== '') ? (string) $record->aiApiKey : null,
            aiBaseUrl: ($record->aiBaseUrl !== null && $record->aiBaseUrl !== '') ? (string) $record->aiBaseUrl : null,
            aiVisibilityEnabled: (bool) ($record->aiVisibilityEnabled ?? false),
            aiVisibilityEngines: Json::decodeStringList(is_string($record->aiVisibilityEngines ?? null) ? $record->aiVisibilityEngines : null),
            aiVisibilityCompetitorDomains: Json::decodeStringList(is_string($record->aiVisibilityCompetitorDomains ?? null) ? $record->aiVisibilityCompetitorDomains : null),
            aiVisibilityMaxPerRun: (int) ($record->aiVisibilityMaxPerRun ?? 50),
            aiVisibilityResultRetentionDays: (int) ($record->aiVisibilityResultRetentionDays ?? 365),
            aiVisibilityCadence: (is_string($record->aiVisibilityCadence ?? null) && $record->aiVisibilityCadence !== '') ? (string) $record->aiVisibilityCadence : 'off',
            aiUsagePolicy: \anvildev\beacon\helpers\AiUsagePolicy::normalize($record->aiUsagePolicy ?? null),
            aiUsagePolicyUrl: ($record->aiUsagePolicyUrl !== null && $record->aiUsagePolicyUrl !== '') ? (string) $record->aiUsagePolicyUrl : null,
            mcpEnabled: (bool) ($record->mcpEnabled ?? false),
        );
    }

    /**
     * Reads `config/beacon.php` (if present) and copies whitelisted keys onto
     * the live Settings model. The file is plain PHP returning an associative
     * array; we only honour keys in CONFIG_FILE_OVERRIDES so the file can't
     * accidentally override DB-managed properties like organization identity.
     */
    private function applyConfigFileOverrides(Settings $settings): Settings
    {
        if (!class_exists(\Craft::class) || \Craft::$app === null) {
            return $settings;
        }
        $config = \Craft::$app->getConfig()->getConfigFromFile('beacon');
        if (!is_array($config) || $config === []) {
            return $settings;
        }
        foreach (self::CONFIG_FILE_OVERRIDES as $key) {
            if (array_key_exists($key, $config)) {
                $settings->{$key} = $config[$key];
            }
        }
        return $this->clampBounds($settings);
    }

    /**
     * Enforce the documented numeric/enum bounds that the plain Settings DTO
     * can't validate on its own. Applied to every resolved Settings (record,
     * config-override, and rowless-default paths all funnel through
     * applyConfigFileOverrides), so an out-of-range config value or stale DB
     * value can't silently mis-score.
     */
    private function clampBounds(Settings $settings): Settings
    {
        // "1 fact per N words" target — documented bounds 30–400 (config.php).
        $settings->geoScoreFactDensityTarget = max(30, min(400, $settings->geoScoreFactDensityTarget));
        // 'llm' mode is not implemented; coerce to heuristic.
        $settings->geoScoreClaimDetectionMode = $this->normalizeDetectionMode($settings->geoScoreClaimDetectionMode);
        $settings->geoScoreFactDetectionMode = $this->normalizeDetectionMode($settings->geoScoreFactDetectionMode);
        return $settings;
    }

    /**
     * Detection modes currently implemented. Add 'llm' here once that path ships.
     *
     * @var list<string>
     */
    private const IMPLEMENTED_DETECTION_MODES = ['heuristic'];

    private function normalizeDetectionMode(string $mode): string
    {
        return in_array($mode, self::IMPLEMENTED_DETECTION_MODES, true) ? $mode : 'heuristic';
    }

    /**
     * @param array<mixed, mixed>|string|null $raw
     * @return array<string,float>
     */
    private function decodePillarWeights(array|string|null $raw): array
    {
        $decoded = Json::decodeAssoc($raw);
        if ($decoded === null) {
            return [];
        }
        $out = [];
        foreach ($decoded as $handle => $weight) {
            if (is_string($handle) && is_numeric($weight)) {
                $out[$handle] = (float) $weight;
            }
        }
        return $out;
    }

    /**
     * @param array<mixed, mixed>|string|null $raw
     * @return array<string,bool>|null
     */
    private function decodeRobotsDirectivesEnabled(array|string|null $raw): ?array
    {
        $decoded = Json::decodeAssoc($raw);
        if ($decoded === null) {
            return null;
        }
        $clean = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $clean[$key] = (bool) $value;
            }
        }
        return $clean;
    }

    /**
     * @return array<string,mixed>
     */
    public function getGeoDefaults(): array
    {
        return $this->get()->toGeoDefaults();
    }

    /**
     * Persists the global settings to the singleton row and refreshes the
     * request-level cache so subsequent get() calls return the saved values.
     */
    public function save(Settings $settings): void
    {
        $record = SettingsRecord::findOne(1) ?? new SettingsRecord(['id' => 1]);
        $record->titleTemplate = $settings->titleTemplate;
        $record->autoCanonicalEnabled = $settings->autoCanonicalEnabled;
        $record->descriptionTemplate = $settings->descriptionTemplate;
        $record->organizationName = $settings->organizationName;
        $record->organizationLogoAssetId = $settings->organizationLogoAssetId;
        $record->organizationImageAssetId = $settings->organizationImageAssetId;
        $record->socialProfiles = Json::encode((object) $settings->socialProfiles, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $record->identityType = $this->normalizeIdentityType($settings->identityType);
        $record->identityAdvanced = Json::encode($settings->identityAdvanced);
        $record->sectionSeoDefaults = Json::encode($settings->sectionSeoDefaults);
        // The column arrives with m261202_000001; a save that runs before the
        // migration (console, queue) must not fail on it.
        if ($record->hasAttribute('entryTypeMetaDefaults')) {
            $record->entryTypeMetaDefaults = Json::encode($settings->entryTypeMetaDefaults);
        }
        $record->metaCacheDuration = $this->normalizeMetaCacheDuration($settings->metaCacheDuration);
        $record->staleThresholdDays = $settings->staleThresholdDays;
        $record->botLogRetentionDays = $settings->botLogRetentionDays;
        $record->defaultSocialImageId = $settings->defaultSocialImageId;
        $record->hreflangEnabled = $settings->hreflangEnabled;
        $record->hreflangXDefaultSiteHandle = $settings->hreflangXDefaultSiteHandle;
        $record->geoMarkdownEnabled = $settings->geoMarkdownEnabled;
        $record->geoMarkdownBodyFieldHandle = $settings->geoMarkdownBodyFieldHandle;
        $record->geoMarkdownNegotiateAcceptHeader = $settings->geoMarkdownNegotiateAcceptHeader;
        $record->geoMarkdownMdSuffixEnabled = $settings->geoMarkdownMdSuffixEnabled;
        $record->geoMarkdownExcerptFallbackToDescription = $settings->geoMarkdownExcerptFallbackToDescription;
        $record->geoMarkdownAutoServeBots = $settings->geoMarkdownAutoServeBots;
        $record->geoProvenanceSchemaEnabled = $settings->geoProvenanceSchemaEnabled;
        $record->robotsDirectivesEnabled = $settings->robotsDirectivesEnabled === null
            ? null
            : Json::encode($settings->robotsDirectivesEnabled);
        $record->indexNowEnabled = $settings->indexNowEnabled;
        $record->authorPagesEnabled = $settings->authorPagesEnabled;
        $record->authorPagesUriPrefix = $this->normalizeAuthorPagesUriPrefix($settings->authorPagesUriPrefix);
        $record->geoScoreEnabled = $settings->geoScoreEnabled;
        $record->geoScorePillarWeights = $settings->geoScorePillarWeights === []
            ? null
            : Json::encode($settings->geoScorePillarWeights);
        $record->geoScoreClaimDetectionMode = $this->normalizeDetectionMode($settings->geoScoreClaimDetectionMode);
        $record->geoScoreFactDetectionMode = $this->normalizeDetectionMode($settings->geoScoreFactDetectionMode);
        $record->aiEnabled = $settings->aiEnabled;
        $record->aiProvider = $settings->aiProvider;
        $record->aiModel = $settings->aiModel;
        $record->aiApiKey = $settings->aiApiKey;
        $record->aiBaseUrl = $settings->aiBaseUrl;
        $record->aiVisibilityEnabled = $settings->aiVisibilityEnabled;
        $record->aiVisibilityEngines = Json::encode(array_values($settings->aiVisibilityEngines));
        $record->aiVisibilityCompetitorDomains = Json::encode(array_values($settings->aiVisibilityCompetitorDomains));
        $record->aiVisibilityMaxPerRun = $settings->aiVisibilityMaxPerRun;
        $record->aiVisibilityResultRetentionDays = $settings->aiVisibilityResultRetentionDays;
        $record->aiVisibilityCadence = $settings->aiVisibilityCadence;
        $record->aiUsagePolicy = $settings->aiUsagePolicy;
        $record->aiUsagePolicyUrl = $settings->aiUsagePolicyUrl;
        $record->mcpEnabled = $settings->mcpEnabled;
        $record->dateUpdated = Db::now();
        $changedOutputs = $this->renderCachesToClear($record);
        $record->save(false);

        $this->cached = $settings;
        // Best effort, like the cache writes: the settings are already saved.
        foreach ($changedOutputs as $type) {
            try {
                Plugin::$plugin?->renderCache->flush(null, $type);
            } catch (Throwable $e) {
                Craft::warning('Beacon: render cache flush failed after a settings save: ' . $e->getMessage(), 'beacon');
            }
        }
    }

    /**
     * The render-cached outputs that read a changed setting (issue #93). Other
     * outputs read per-site settings, whose saves invalidate them. The values are
     * compared as strings, because the database returns IDs as strings.
     *
     * @return list<RenderCacheType>
     */
    private function renderCachesToClear(SettingsRecord $record): array
    {
        $types = [];
        foreach (self::RENDER_CACHE_INPUTS as $attribute => $type) {
            // entryTypeMetaDefaults is missing before m261202_000001 runs.
            if ($record->hasAttribute($attribute) && (string) $record->getOldAttribute($attribute) !== (string) $record->getAttribute($attribute)) {
                $types[$type->value] = $type;
            }
        }
        return array_values($types);
    }

    /**
     * Decodes the stored entry-type meta mapping. Rows are normalized through
     * {@see EntryTypeMetaMapping::normalizeMap()}, so stale or hand-edited
     * values outside the allowed sets are dropped.
     *
     * @param array<mixed, mixed>|string|null $raw
     * @return MappingMap
     */
    private function decodeEntryTypeMetaDefaults(array|string|null $raw): array
    {
        return EntryTypeMetaMapping::normalizeMap(Json::decodeAssoc($raw) ?? []);
    }

    /**
     * @param array<mixed, mixed>|string|null $raw
     * @return array<string,array<string,string>>
     */
    private function decodeSectionSeoDefaults(array|string|null $raw): array
    {
        $decoded = Json::decodeAssoc($raw);
        if ($decoded === null) {
            return [];
        }

        $clean = [];
        foreach ($decoded as $sectionHandle => $row) {
            if (!is_string($sectionHandle) || !is_array($row)) {
                continue;
            }
            $titleTemplate = trim((string) ($row['titleTemplate'] ?? ''));
            $descriptionTemplate = trim((string) ($row['descriptionTemplate'] ?? ''));
            // Per-section AI-usage policy is stored alongside the SEO templates
            // by SettingsController::parseSectionSeoDefaults(). Preserve it here
            // (and keep aiUsage-only rows) so AiUsageService / MetaResolverService
            // can read it — otherwise section-level policies are silently lost.
            $aiUsage = is_string($row['aiUsage'] ?? null) ? trim($row['aiUsage']) : '';
            if ($titleTemplate === '' && $descriptionTemplate === '' && $aiUsage === '') {
                continue;
            }
            $clean[$sectionHandle] = [
                'titleTemplate' => $titleTemplate,
                'descriptionTemplate' => $descriptionTemplate,
            ];
            if ($aiUsage !== '') {
                $clean[$sectionHandle]['aiUsage'] = $aiUsage;
            }
        }

        return $clean;
    }

    /**
     * Trim slashes/whitespace and fall back to 'authors' when blank — guarantees
     * AuthorElement::getUriFormat() always has a usable, slash-free prefix.
     */
    private function normalizeAuthorPagesUriPrefix(string|int|float|bool|null $value): string
    {
        $clean = trim((string) ($value ?? ''), "/ \t\n\r\0\x0B");
        return $clean !== '' ? $clean : 'authors';
    }

    private function normalizeIdentityType(string|int|float|bool|null $value): string
    {
        return \anvildev\beacon\helpers\IdentityTypes::normalize(trim((string) $value));
    }

    /**
     * Reads the JSON map persisted in `beacon_settings.socialProfiles` and
     * filters it down to known platform keys with non-empty string URLs.
     *
     * @param array<mixed, mixed>|string|null $raw
     * @return array<string,string>
     */
    private function decodeSocialProfiles(array|string|null $raw): array
    {
        $decoded = Json::decodeAssoc($raw);
        if ($decoded === null) {
            return [];
        }
        $known = \anvildev\beacon\helpers\SocialPlatforms::keys();
        $clean = [];
        foreach ($known as $key) {
            $value = $decoded[$key] ?? null;
            if (is_string($value) && ($trimmed = trim($value)) !== '') {
                $clean[$key] = $trimmed;
            }
        }
        return $clean;
    }

    /**
     * @param array<mixed, mixed>|string|null $raw
     * @return array<string,mixed>
     */
    private function decodeIdentityAdvanced(array|string|null $raw): array
    {
        /** @var array<string, mixed> */
        return Json::decodeAssoc($raw) ?? [];
    }

    private function normalizeMetaCacheDuration(string|int|float|bool|null $value): ?int
    {
        if (!is_numeric($value)) {
            return null;
        }
        $int = (int) $value;
        return $int > 0 ? $int : null;
    }
}
