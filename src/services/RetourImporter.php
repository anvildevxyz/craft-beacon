<?php

namespace anvildev\beacon\services;

use anvildev\beacon\elements\RedirectElement;
use anvildev\beacon\enums\RedirectQueryStringMode;
use anvildev\beacon\enums\RedirectSource;
use anvildev\beacon\enums\RedirectStatusCode;
use anvildev\beacon\enums\RedirectType;
use anvildev\beacon\models\RetourImportResult;
use anvildev\beacon\Plugin;
use Craft;
use craft\db\Query;
use craft\enums\PropagationMethod;
use craft\models\Site;
use yii\base\Component;

/**
 * Imports the static redirects of the Retour plugin from its database table.
 *
 * Retour matches the full request path; Beacon matches the site-relative path
 * without a trailing slash. Each rule is converted so that it matches the same
 * requests, and a rule that cannot be converted is reported, never guessed.
 *
 * @phpstan-import-type RetourIssue from \anvildev\beacon\models\RetourImportResult
 * @phpstan-type SiteLocation array{id:int, host:string, prefix:string}
 * @phpstan-type ConvertedRule array{sourceUri:string, type:RedirectType, queryStringMode:RedirectQueryStringMode, statusCode:int, targets:array<int,string>, warnings:list<string>}
 * @phpstan-type RetourSettings array{preserveQueryString:bool, alwaysStripQueryString:bool, resolveCraftSites:bool}
 */
class RetourImporter extends Component
{
    public const TABLE = '{{%retour_static_redirects}}';

    /**
     * Whether the Retour table exists. Retour itself does not have to be enabled.
     */
    public function isAvailable(): bool
    {
        return Craft::$app->getDb()->tableExists(self::TABLE);
    }

    /**
     * Imports every Retour redirect inside a single transaction.
     *
     * A source that already has a Beacon redirect on the same site is skipped,
     * so the import can run more than once.
     *
     * @param bool $dryRun Convert and validate only; save nothing.
     * @throws \Throwable if the import transaction cannot be committed.
     */
    public function import(bool $dryRun = false): RetourImportResult
    {
        $rows = (new Query())
            ->from(self::TABLE)
            ->orderBy(['priority' => SORT_ASC, 'id' => SORT_ASC])
            ->all();
        $sites = array_map(self::siteLocation(...), Craft::$app->getSites()->getAllSites());
        $settings = $this->retourSettings();

        $skipped = [];
        $warnings = [];
        $rules = [];
        foreach ($rows as $row) {
            $rule = self::convert($row, $sites, $settings);
            if (is_string($rule)) {
                $skipped[] = self::issue($row, $rule);
                continue;
            }
            $rules[] = ['row' => $row, 'rule' => $rule];
        }

        // Site-specific exact rules go first. Otherwise an all-sites rule with the
        // same source would claim it, and the more specific rule would be skipped.
        // Regex rules can overlap, so they keep their Retour priority.
        $rank = static fn(array $r): int => $r['rule']['type'] === RedirectType::Regex ? PHP_INT_MAX : count($r['rule']['targets']);
        usort($rules, static fn(array $a, array $b): int => $rank($a) <=> $rank($b));

        $isShared = static fn(array $row, array $targets): bool => empty($row['siteId'])
            && count($targets) === count($sites)
            && count(array_unique($targets)) === 1;
        // Beacon matches site-specific rules before all-sites rules. A mix of both
        // would change the regex priority, so one split rule splits all of them.
        $splitRegex = array_filter(
            $rules,
            static fn(array $r): bool => $r['rule']['type'] === RedirectType::Regex && !$isShared($r['row'], $r['rule']['targets']),
        ) !== [];

        $inserted = 0;
        $run = function() use ($rules, $isShared, $splitRegex, $dryRun, &$inserted, &$skipped, &$warnings): void {
            $sortOrder = Plugin::$plugin->redirects->nextSortOrder();
            $claimed = $this->claimedSources();

            foreach ($rules as ['row' => $row, 'rule' => $rule]) {
                $sourceKey = self::sourceKey($rule['type']->value, $rule['sourceUri']);
                $targets = array_filter(
                    $rule['targets'],
                    static fn(int $siteId): bool => !isset($claimed[$siteId][$sourceKey]),
                    ARRAY_FILTER_USE_KEY,
                );
                if ($targets === []) {
                    $skipped[] = self::issue($row, 'a Beacon redirect with this source already exists');
                    continue;
                }

                // One all-sites element when every site shares the target, else one element per site.
                $isAllSites = $isShared($row, $targets) && !($splitRegex && $rule['type'] === RedirectType::Regex);
                $elements = $this->createElements($rule, $targets, $isAllSites, $sortOrder);
                $sortOrder += count($elements);

                $reason = $this->saveAll($elements, $dryRun);
                if ($reason !== null) {
                    $skipped[] = self::issue($row, $reason);
                    continue;
                }

                $inserted++;
                foreach (array_keys($targets) as $siteId) {
                    $claimed[$siteId][$sourceKey] = true;
                }
                foreach ($rule['warnings'] as $warning) {
                    $warnings[] = self::issue($row, $warning);
                }
            }
        };

        $dryRun ? $run() : Craft::$app->getDb()->transaction($run);

        return new RetourImportResult($inserted, $skipped, $warnings);
    }

    /**
     * Sources of the existing redirects, as `[siteId][source key] => true`.
     *
     * @return array<int, array<string, true>>
     */
    private function claimedSources(): array
    {
        $rows = (new Query())
            ->select(['es.siteId', 'r.sourceUri', 'r.type'])
            ->from(['r' => '{{%beacon_redirects}}'])
            ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[r.id]]')
            ->innerJoin(['es' => '{{%elements_sites}}'], '[[es.elementId]] = [[r.id]]')
            ->where(['e.dateDeleted' => null])
            ->all();
        $claimed = [];
        foreach ($rows as $row) {
            $claimed[(int) $row['siteId']][self::sourceKey((string) $row['type'], (string) $row['sourceUri'])] = true;
        }
        return $claimed;
    }

    /**
     * Letter case has a meaning in a regex (`\d` and `\D`), but not in a path.
     */
    private static function sourceKey(string $type, string $source): string
    {
        return $type === RedirectType::Regex->value ? $source : mb_strtolower($source);
    }

    /**
     * @param ConvertedRule $rule
     * @param non-empty-array<int, string> $targets
     * @return list<RedirectElement>
     */
    private function createElements(array $rule, array $targets, bool $isAllSites, int $sortOrder): array
    {
        if ($isAllSites) {
            $siteId = array_key_first($targets);
            return [$this->createElement($rule, $siteId, $targets[$siteId], PropagationMethod::All, $sortOrder)];
        }
        $elements = [];
        foreach ($targets as $siteId => $target) {
            $elements[] = $this->createElement($rule, $siteId, $target, PropagationMethod::None, $sortOrder++);
        }
        return $elements;
    }

    /**
     * @param ConvertedRule $rule
     */
    private function createElement(array $rule, int $siteId, string $target, PropagationMethod $propagation, int $sortOrder): RedirectElement
    {
        $el = new RedirectElement();
        $el->siteId = $siteId;
        $el->propagationMethod = $propagation;
        $el->title = $rule['sourceUri'];
        $el->sourceUri = $rule['sourceUri'];
        $el->targetUri = $target;
        $el->statusCode = $rule['statusCode'];
        $el->type = $rule['type']->value;
        $el->queryStringMode = $rule['queryStringMode']->value;
        $el->source = RedirectSource::RetourImport->value;
        $el->sortOrder = $sortOrder;
        return $el;
    }

    /**
     * Validates every element before it saves the first one, so that a rule is
     * never imported for only some of its sites.
     *
     * @param list<RedirectElement> $elements
     * @return string|null The reason for the failure, or null on success.
     */
    private function saveAll(array $elements, bool $dryRun): ?string
    {
        foreach ($elements as $el) {
            if (!$el->validate()) {
                return implode(' ', array_unique($el->getFirstErrors()));
            }
        }
        if ($dryRun) {
            return null;
        }
        foreach ($elements as $el) {
            if (!Craft::$app->getElements()->saveElement($el, false)) {
                return 'the redirect could not be saved';
            }
        }
        return null;
    }

    /**
     * Converts one Retour row. `targets` maps each site ID to its target URI.
     *
     * @param array<string, mixed> $row
     * @param array<SiteLocation> $sites
     * @param RetourSettings $settings
     * @return ConvertedRule|string The converted rule, or the reason why it cannot be imported.
     */
    private static function convert(array $row, array $sites, array $settings): array|string
    {
        if (!$row['enabled']) {
            return 'the redirect is disabled in Retour';
        }
        $statusCode = (int) $row['redirectHttpCode'];
        if (RedirectStatusCode::tryFrom($statusCode) === null) {
            return "Beacon does not support the status code $statusCode";
        }
        $type = match ($row['redirectMatchType']) {
            'exactmatch' => RedirectType::Exact,
            'regexmatch' => RedirectType::Regex,
            default => null,
        };
        if ($type === null) {
            return "Beacon does not support the match type \"{$row['redirectMatchType']}\"";
        }
        $source = trim((string) $row['redirectSrcUrlParsed']);
        $target = trim((string) $row['redirectDestUrl']);
        if ($source === '' || $target === '') {
            return 'the source or the target is empty';
        }
        if (str_contains($target, '{') && $type === RedirectType::Exact) {
            return 'the target contains a reference tag';
        }

        $allPrefixes = array_filter(array_column($sites, 'prefix'));
        if (!empty($row['siteId'])) {
            $sites = array_filter($sites, static fn(array $s): bool => $s['id'] === (int) $row['siteId']);
            if ($sites === []) {
                return 'the site of the redirect does not exist';
            }
        }

        $isFullUrl = $row['redirectSrcMatch'] === 'fullurl';
        if ($isFullUrl) {
            if ($type === RedirectType::Regex) {
                return 'Beacon cannot match a regex against the full URL';
            }
            [$host, $source] = self::splitUrl($source);
            $sites = array_filter($sites, static fn(array $s): bool => $host !== '' && $s['host'] === $host);
            if ($sites === []) {
                return 'the domain of the source does not belong to a site of the redirect';
            }
        }

        $warnings = [];
        $anchor = '';
        if ($type === RedirectType::Regex) {
            [$anchor, $source, $coversWholeUrl] = self::parseRegex($source);
            $target = (string) preg_replace('/\\\\(\d{1,2})|\$\{(\d{1,2})\}/', '\$$1$2', $target);
            if (preg_match('/\$0(?!\d)/', $target) === 1) {
                return 'Beacon does not support $0 in the target';
            }
            // Retour replaces only the matched part of the URL, Beacon the whole URL.
            if (!$coversWholeUrl) {
                $warnings[] = 'the regex can match only a part of the URL. Retour keeps the other part, Beacon does not. Check this redirect';
            }
        }

        [$sites, $source] = self::stripSitePrefix($source, $sites, $isFullUrl);
        if ($sites === []) {
            return 'no site of the redirect serves the source URL';
        }

        // Beacon request paths have no trailing slash.
        $keepsQuery = $settings['preserveQueryString'];
        if ($type === RedirectType::Regex) {
            $hasQuery = str_contains($source, '\?');
            // Retour also matches the query string, so a last wildcard group carries it to the target.
            $keepsQuery = $keepsQuery || (!$settings['alwaysStripQueryString']
                && preg_match('~\(\.[*+]\)\$?$~', $source) === 1
                && preg_match('~\$\d+$~', $target) === 1);
            if (self::canMatchSitePrefix($source, $sites)) {
                $warnings[] = 'the regex can match a site path such as /de. Beacon matches the URL without the site path. Check this redirect';
            }
            $source = '(?i)' . $anchor . self::makeTrailingSlashOptional($source);
        } else {
            [$path, $query] = array_pad(explode('?', $source, 2), 2, '');
            $hasQuery = $query !== '';
            $source = '/' . trim($path, '/') . ($hasQuery ? '?' . $query : '');
        }

        $targets = [];
        foreach ($sites as $site) {
            $siteTarget = self::siteTarget($target, $site['prefix'], $allPrefixes, $settings['resolveCraftSites'] && !$isFullUrl);
            if ($type === RedirectType::Regex || !self::isLoop($source, $siteTarget, $site)) {
                $targets[$site['id']] = $siteTarget;
            }
        }
        if ($targets === []) {
            return 'the redirect points to itself, because Beacon ignores a trailing slash';
        }

        return [
            'sourceUri' => $source,
            'type' => $type,
            'queryStringMode' => match (true) {
                $hasQuery => RedirectQueryStringMode::Match,
                $keepsQuery => RedirectQueryStringMode::Preserve,
                default => RedirectQueryStringMode::Ignore,
            },
            'statusCode' => $statusCode,
            'targets' => $targets,
            'warnings' => $warnings,
        ];
    }

    /**
     * @return array{0:string, 1:string, 2:bool} The `^` anchor, the rest of the regex, and whether it covers the whole URL.
     */
    private static function parseRegex(string $source): array
    {
        $source = str_replace('\/', '/', $source);
        $anchor = str_starts_with($source, '^') ? '^' : '';
        $source = substr($source, strlen($anchor));
        $coversWholeUrl = ($anchor !== '' || preg_match('/^\(?\.\*/', $source) === 1)
            && preg_match('/(\$|\.[*+]\)?)$/', $source) === 1;
        return [$anchor, $source, $coversWholeUrl];
    }

    /**
     * Adapts a regex that expects a slash before its end, before a last wildcard,
     * or before the query string.
     */
    private static function makeTrailingSlashOptional(string $source): string
    {
        $source = (string) preg_replace('~/\$$~', '/?$', str_replace('/\?', '/?\?', $source));
        if (preg_match('~^(.*)/(\(\.\*\)|\.\*)\$?$~', $source, $m) !== 1) {
            return $source;
        }
        // An earlier quantifier that can match a slash would take the text of the
        // last wildcard, so only `\d`, `\w` and classes without a slash may have one.
        $rest = preg_replace('~(\\\\[dw]|\[(?!\^)[^\]/]*\]|\[\^[^\]]*/[^\]]*\])[*+]~', '', $m[1]);
        return preg_match('~[*+{]~', (string) $rest) === 1 ? $source : "$m[1](?:/$m[2])?$";
    }

    /**
     * Whether the first path segment of a regex, such as `(de|en)`, matches the
     * base path of a site.
     *
     * @param array<SiteLocation> $sites
     */
    private static function canMatchSitePrefix(string $source, array $sites): bool
    {
        if (preg_match('~^/?((?:\([^)]*\)|\[[^\]]*\]|[^/(\[])+)~', $source, $m) !== 1) {
            return false;
        }
        foreach ($sites as $site) {
            if ($site['prefix'] !== '' && @preg_match('`^(?:' . $m[1] . ')$`i', ltrim($site['prefix'], '/')) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Removes the base path of a site (`/de`) from the source and keeps only the
     * sites with that base path. Without a match, a full URL belongs only to the
     * sites without a base path; a plain path applies to all of them.
     *
     * @param array<SiteLocation> $sites
     * @return array{0:array<SiteLocation>, 1:string}
     */
    private static function stripSitePrefix(string $source, array $sites, bool $isFullUrl): array
    {
        $prefix = '';
        foreach ($sites as $site) {
            if (strlen($site['prefix']) > strlen($prefix) && self::hasPrefix($source, $site['prefix'])) {
                $prefix = $site['prefix'];
            }
        }
        if ($prefix === '' && !$isFullUrl) {
            return [$sites, $source];
        }
        return [
            array_filter($sites, static fn(array $s): bool => $s['prefix'] === $prefix),
            substr($source, strlen($prefix)),
        ];
    }

    /**
     * Retour always adds the base path of the site to a target without a leading
     * slash. It adds it to a root-relative target only with `resolveCraftSites`,
     * and only if the target does not start with the base path of any site.
     *
     * @param array<string> $allPrefixes
     */
    private static function siteTarget(string $target, string $prefix, array $allPrefixes, bool $resolve): string
    {
        if (preg_match('~^\w(?![\w+.-]*:)~', $target) === 1) {
            $target = '/' . $target;
            $resolve = true;
        }
        if (!$resolve || !str_starts_with($target, '/')) {
            return $target;
        }
        foreach ($allPrefixes as $anyPrefix) {
            if (self::hasPrefix($target, $anyPrefix)) {
                return $target;
            }
        }
        return $prefix . $target;
    }

    private static function hasPrefix(string $path, string $prefix): bool
    {
        return preg_match('~^' . preg_quote($prefix, '~') . '(?=[/?]|$)~i', $path) === 1;
    }

    /**
     * @param SiteLocation $site
     */
    private static function isLoop(string $source, string $target, array $site): bool
    {
        [$host, $path] = self::splitUrl($target);
        if ($host !== '' && $host !== $site['host']) {
            return false;
        }
        return strcasecmp(rtrim($site['prefix'] . $source, '/'), rtrim($path, '/')) === 0;
    }

    /**
     * @return array{0:string, 1:string} The lowercase host (empty for a path) and the rest of the URL.
     */
    private static function splitUrl(string $url): array
    {
        return preg_match('~^https?://([^/?#]+)(.*)$~i', $url, $m) === 1
            ? [strtolower($m[1]), $m[2]]
            : ['', $url];
    }

    /**
     * @return SiteLocation
     */
    private static function siteLocation(Site $site): array
    {
        [$host, $path] = self::splitUrl((string) $site->getBaseUrl());
        $path = trim($path, '/');
        return ['id' => (int) $site->id, 'host' => $host, 'prefix' => $path === '' ? '' : '/' . $path];
    }

    /**
     * Reads the Retour settings that change the result of a redirect. The
     * config file wins over the project config, as it does in Retour.
     *
     * @return RetourSettings
     */
    private function retourSettings(): array
    {
        $stored = Craft::$app->getProjectConfig()->get('plugins.retour.settings');
        $file = Craft::$app->getConfig()->getConfigFromFile('retour');
        $settings = array_merge(is_array($stored) ? $stored : [], is_array($file) ? $file : []);
        return [
            'preserveQueryString' => (bool) ($settings['preserveQueryString'] ?? false),
            'alwaysStripQueryString' => (bool) ($settings['alwaysStripQueryString'] ?? false),
            'resolveCraftSites' => (bool) ($settings['resolveCraftSites'] ?? true),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return RetourIssue
     */
    private static function issue(array $row, string $reason): array
    {
        return ['redirectId' => (int) $row['id'], 'reason' => "{$row['redirectSrcUrlParsed']}: $reason"];
    }
}
