<?php

namespace anvildev\beacon\helpers;

use anvildev\beacon\models\SeoMeta;
use anvildev\beacon\Plugin;
use craft\helpers\Json;

/**
 * Builds the flat, ordered tag-descriptor list behind `craft.beacon.headTags()`
 * and the `headTags` GraphQL field. Holds the meta-tag-row mapping (which
 * `SeoMeta` fields become which tag names) in one place, shared with
 * {@see \anvildev\beacon\variables\BeaconVariable::head()}'s HTML renderer,
 * so the two output shapes can't drift apart.
 *
 * @phpstan-import-type MetaTag from \anvildev\beacon\models\SeoMeta
 * @phpstan-import-type HeadTag from \anvildev\beacon\types\ArrayShapes
 */
final class HeadTags
{
    public const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP;

    private function __construct()
    {
    }

    /**
     * Builds the ordered tag list for `craft.beacon.headTags()` and the
     * GraphQL `headTags` field.
     *
     * The list holds: title, canonical, hreflang alternates, meta tags,
     * extraMetaTags, AI-usage tags, one combined JSON-LD schema script, and
     * one breadcrumb JSON-LD script.
     *
     * `$linksAfterCanonical` and `$linksAfterAlternates` carry extra link
     * tags for the current request only. `BeaconVariable` passes the
     * markdown-alternate and llms.txt discovery links in
     * `$linksAfterCanonical`, and the pagination links in
     * `$linksAfterAlternates`. `EntryBeaconResolver` passes an empty array
     * for both, since it resolves one entry, not a request.
     *
     * @param array<string,MetaTag> $metaTagMap the meta-tag rows to render.
     *     `BeaconVariable` applies `setTag()`/`removeTag()` overrides before
     *     this call. `EntryBeaconResolver` passes the plain map, since it
     *     has no per-request override state.
     * @param list<HeadTag> $linksAfterCanonical extra `<link>` tags to
     *     insert right after the canonical link
     * @param list<HeadTag> $linksAfterAlternates extra `<link>` tags to
     *     insert right after the hreflang alternates
     * @param list<array<string,mixed>> $schemas raw JSON-LD nodes
     * @param array<string,mixed>|null $breadcrumbJsonLd
     * @return list<HeadTag>
     */
    public static function assemble(
        SeoMeta $meta,
        array $metaTagMap,
        array $linksAfterCanonical,
        array $linksAfterAlternates,
        array $schemas,
        ?array $breadcrumbJsonLd,
    ): array {
        $tags = [self::title($meta->title)];

        if (is_string($meta->canonical) && $meta->canonical !== '') {
            $tags[] = self::link(['rel' => 'canonical', 'href' => $meta->canonical]);
        }
        array_push($tags, ...$linksAfterCanonical);

        foreach ($meta->alternates as $alternate) {
            $tags[] = self::link(['rel' => 'alternate', 'hreflang' => $alternate['hreflang'], 'href' => $alternate['href']]);
        }
        array_push($tags, ...$linksAfterAlternates);

        array_push($tags, ...self::metaRowsToTags($metaTagMap));
        array_push($tags, ...self::metaRowsToTags($meta->extraMetaTags));
        array_push($tags, ...self::metaRowsToTags(self::aiUsageMetaTagRows($meta)));

        if ($schemas !== []) {
            $tags[] = self::jsonLd(count($schemas) === 1 ? $schemas[0] : $schemas);
        }

        if ($breadcrumbJsonLd !== null) {
            $tags[] = self::jsonLd($breadcrumbJsonLd);
        }

        return $tags;
    }

    /**
     * Name-keyed `<meta>` rows for description/robots/OG/Twitter/article-time
     * — the same rows {@see \anvildev\beacon\variables\BeaconVariable::tags()}
     * returns and `head()` renders.
     *
     * @return array<string,MetaTag>
     */
    public static function metaTagMap(SeoMeta $meta): array
    {
        $tags = [];
        if ($meta->description !== '') {
            $tags['description'] = ['attr' => 'name', 'name' => 'description', 'content' => $meta->description];
        }
        if (!empty($meta->robots)) {
            $tags['robots'] = ['attr' => 'name', 'name' => 'robots', 'content' => implode(', ', $meta->robots)];
        }
        // Each row: [source-array, key→tag-name map, attr type]
        $isArticle = ($meta->openGraph['type'] ?? '') === 'article';
        $groups = [
            [$meta->openGraph, [
                'title' => 'og:title',
                'description' => 'og:description',
                'type' => 'og:type',
                'siteName' => 'og:site_name',
                'url' => 'og:url',
                'image' => 'og:image',
                'imageWidth' => 'og:image:width',
                'imageHeight' => 'og:image:height',
                'imageAlt' => 'og:image:alt',
                'locale' => 'og:locale',
            ], 'property'],
            [$meta->twitter, [
                'card' => 'twitter:card',
                'title' => 'twitter:title',
                'description' => 'twitter:description',
                'image' => 'twitter:image',
                'site' => 'twitter:site',
                'creator' => 'twitter:creator',
            ], 'name'],
        ];
        if ($isArticle && !empty($meta->articleTimes)) {
            $groups[] = [$meta->articleTimes, [
                'publishedTime' => 'article:published_time',
                'modifiedTime' => 'article:modified_time',
            ], 'property'];
        }
        foreach ($groups as [$source, $map, $attr]) {
            foreach ($map as $key => $name) {
                $value = $source[$key] ?? null;
                if (is_scalar($value) && (string) $value !== '') {
                    $tags[$name] = ['attr' => $attr, 'name' => $name, 'content' => (string) $value];
                }
            }
        }
        return $tags;
    }

    /**
     * `tdm-reservation` / `tdm-policy` rows for a restrictive AI-usage policy
     * — the same rows `head()` renders in its AI-usage meta section.
     *
     * @return list<MetaTag>
     */
    public static function aiUsageMetaTagRows(SeoMeta $meta): array
    {
        if (!AiUsagePolicy::isRestrictive($meta->aiUsagePolicy)) {
            return [];
        }
        $rows = [
            ['attr' => 'name', 'name' => 'tdm-reservation', 'content' => (string) AiUsagePolicy::tdmReservation($meta->aiUsagePolicy)],
        ];
        $policyUrl = Plugin::$plugin?->settings->get()->aiUsagePolicyUrl;
        if (is_string($policyUrl) && trim($policyUrl) !== '') {
            $rows[] = ['attr' => 'name', 'name' => 'tdm-policy', 'content' => trim($policyUrl)];
        }
        return $rows;
    }

    /**
     * Converts MetaTag rows into `<meta>` tag descriptors, skipping
     * empty-content rows the same way `head()`'s HTML renderer does (a blank
     * `setTag()` override emits nothing).
     *
     * @param iterable<MetaTag> $rows
     * @return list<HeadTag>
     */
    public static function metaRowsToTags(iterable $rows): array
    {
        $tags = [];
        foreach ($rows as $row) {
            if ($row['content'] === '') {
                continue;
            }
            $tags[] = ['tag' => 'meta', 'attrs' => [$row['attr'] => $row['name'], 'content' => $row['content']], 'content' => null];
        }
        return $tags;
    }

    /** @return HeadTag */
    public static function title(string $title): array
    {
        return ['tag' => 'title', 'attrs' => [], 'content' => $title];
    }

    /**
     * @param array<string,string> $attrs
     * @return HeadTag
     */
    public static function link(array $attrs): array
    {
        return ['tag' => 'link', 'attrs' => $attrs, 'content' => null];
    }

    /**
     * @param array<string,mixed>|list<array<string,mixed>> $payload a single JSON-LD node, or a list of nodes
     * @return HeadTag
     */
    public static function jsonLd(array $payload): array
    {
        return ['tag' => 'script', 'attrs' => ['type' => 'application/ld+json'], 'content' => Json::encode($payload, self::JSON_FLAGS)];
    }
}
