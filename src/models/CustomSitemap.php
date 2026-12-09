<?php

namespace anvildev\beacon\models;

use Closure;
use craft\helpers\UrlHelper;
use craft\models\Site;
use Stringable;

/**
 * A standalone sitemap that another plugin or module registers through
 * {@see \anvildev\beacon\Plugin::EVENT_REGISTER_SITEMAPS}. Beacon serves it
 * at `sitemap-{handle}.xml` and does not merge its entries into `sitemap.xml`.
 *
 * @since 1.9.0
 */
class CustomSitemap
{
    /**
     * @param string|Closure(Site): (string|Stringable|null) $body The complete XML document, or a
     *   closure that returns it. Beacon calls the closure only when it serves the file.
     */
    public function __construct(
        public readonly string $handle,
        private readonly string|Closure $body,
        public readonly bool $listInRobots = true,
        public readonly bool $listInIndex = false,
        public readonly ?string $lastmod = null,
    ) {
    }

    /**
     * Returns the XML document, or null when the listener has no document for the site.
     */
    public function render(Site $site): ?string
    {
        $xml = $this->body instanceof Closure ? ($this->body)($site) : $this->body;
        if ($xml instanceof Stringable) {
            $xml = (string) $xml;
        }

        return is_string($xml) && $xml !== '' ? $xml : null;
    }

    public function url(int $siteId): string
    {
        return UrlHelper::siteUrl("sitemap-{$this->handle}.xml", null, null, $siteId);
    }
}
