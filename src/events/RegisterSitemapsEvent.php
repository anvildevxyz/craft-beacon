<?php

namespace anvildev\beacon\events;

use anvildev\beacon\helpers\Strings;
use anvildev\beacon\models\CustomSitemap;
use Closure;
use craft\models\Site;
use InvalidArgumentException;
use Stringable;
use yii\base\Event;

/**
 * Lets a plugin or module register a standalone sitemap for a site. Beacon
 * serves each one at `sitemap-{handle}.xml` with its own document, and does
 * not merge its entries into `sitemap.xml`.
 *
 * Beacon fires this event on `sitemap-*.xml` requests to find the routes,
 * and when it builds `robots.txt` and the sitemap index. Keep listeners cheap: pass a
 * closure as the body, and do the expensive work inside the closure.
 *
 * Duplicate handles: the last registration wins.
 *
 * @see \anvildev\beacon\Plugin::EVENT_REGISTER_SITEMAPS
 * @since 1.9.0
 */
class RegisterSitemapsEvent extends Event
{
    /**
     * Handles that Beacon's own sitemap routes use.
     */
    public const RESERVED_HANDLES = ['news', 'images', 'videos'];

    /**
     * @var array<string, CustomSitemap>
     */
    private array $sitemaps = [];

    /** @param array<string, mixed> $config */
    public function __construct(
        public Site $site,
        array $config = [],
    ) {
        parent::__construct($config);
    }

    /**
     * Registers a standalone sitemap, served at `sitemap-{handle}.xml`.
     *
     * @param string $handle Lowercase letters, digits and hyphens; starts with a letter.
     * @param string|Closure(Site): (string|Stringable|null) $body The complete XML document (a `<urlset>`
     *   or a `<sitemapindex>`), or a closure that returns it. A null or empty body gives a 404.
     * @param bool $listInRobots Add a `Sitemap:` line for it to `robots.txt`.
     * @param bool $listInIndex List it in the `sitemap.xml` index. Beacon then always
     *   serves `sitemap.xml` as an index, with its own URLs in `sitemap-1.xml`, `sitemap-2.xml`, …
     * @param string|null $lastmod The `<lastmod>` value of the index entry (W3C datetime).
     * @throws InvalidArgumentException if the handle is not valid or is reserved.
     */
    public function registerSitemap(
        string $handle,
        string|Closure $body,
        bool $listInRobots = true,
        bool $listInIndex = false,
        ?string $lastmod = null,
    ): void {
        if (!preg_match('/^[a-z][a-z0-9-]{0,63}$/', $handle)) {
            throw new InvalidArgumentException("Invalid sitemap handle \"{$handle}\": use lowercase letters, digits and hyphens, and start with a letter.");
        }
        if (in_array($handle, self::RESERVED_HANDLES, true)) {
            throw new InvalidArgumentException("The sitemap handle \"{$handle}\" is reserved by Beacon.");
        }

        $this->sitemaps[$handle] = new CustomSitemap(
            handle: $handle,
            body: $body,
            listInRobots: $listInRobots,
            listInIndex: $listInIndex,
            lastmod: Strings::trimToNull($lastmod),
        );
    }

    /**
     * @return array<string, CustomSitemap> Keyed by handle.
     */
    public function getSitemaps(): array
    {
        return $this->sitemaps;
    }
}
