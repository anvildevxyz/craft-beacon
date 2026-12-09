<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\controllers\SitemapController;
use anvildev\beacon\enums\RenderCacheType;
use anvildev\beacon\events\RegisterSitemapsEvent;
use anvildev\beacon\events\RegisterSitemapUrlsEvent;
use anvildev\beacon\Plugin;
use Craft;
use craft\models\Site;
use craft\test\TestCase;
use yii\base\Event;
use yii\web\NotFoundHttpException;

/**
 * Standalone sitemaps registered through `Plugin::EVENT_REGISTER_SITEMAPS` (#62):
 * served at their own route, listed in robots.txt and the sitemap index on
 * request, and never merged into the main sitemap.
 */
class CustomSitemapsIntegrationTest extends TestCase
{
    private const PRODUCTS_XML = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://shop.example.com/p/1</loc></url></urlset>';

    protected function _before(): void
    {
        parent::_before();
        $this->flushSitemapCache();
    }

    protected function _after(): void
    {
        Event::off(Plugin::class, Plugin::EVENT_REGISTER_SITEMAPS);
        Event::off(Plugin::class, Plugin::EVENT_REGISTER_SITEMAP_URLS, [$this, 'pushMergedUrl']);
        $this->flushSitemapCache();
        parent::_after();
    }

    public function testControllerServesRegisteredSitemap(): void
    {
        $this->register(static function(RegisterSitemapsEvent $event): void {
            $event->registerSitemap('products', static fn(Site $site): string => self::PRODUCTS_XML);
        });

        $response = $this->controller()->actionCustom('products');

        $this->assertSame(200, $response->statusCode);
        $this->assertStringContainsString('application/xml', (string) $response->headers->get('Content-Type'));
        $this->assertSame(self::PRODUCTS_XML, $response->content);
        $this->assertStringContainsString('beacon-sitemap-custom-products', (string) $response->headers->get('Cache-Tag'));
    }

    public function testControllerThrowsNotFoundForUnknownHandle(): void
    {
        $this->register(static function(RegisterSitemapsEvent $event): void {
            $event->registerSitemap('products', self::PRODUCTS_XML);
        });

        $this->expectException(NotFoundHttpException::class);
        $this->controller()->actionCustom('catalog');
    }

    public function testControllerThrowsNotFoundWhenBodyIsNull(): void
    {
        $this->register(static function(RegisterSitemapsEvent $event): void {
            $event->registerSitemap('products', static fn(Site $site): ?string => null);
        });

        $this->expectException(NotFoundHttpException::class);
        $this->controller()->actionCustom('products');
    }

    public function testRobotsTxtListsOnlySitemapsThatAskForIt(): void
    {
        $this->register(static function(RegisterSitemapsEvent $event): void {
            $event->registerSitemap('products', self::PRODUCTS_XML);
            $event->registerSitemap('hidden', self::PRODUCTS_XML, listInRobots: false);
        });

        $robots = Plugin::getInstance()->publicFiles->robotsTxt($this->site());

        $this->assertStringContainsString("Sitemap: {$this->url('sitemap-products.xml')}\n", $robots);
        $this->assertStringNotContainsString('sitemap-hidden.xml', $robots);
    }

    public function testMainSitemapStaysAUrlsetWhenNoSitemapAsksForTheIndex(): void
    {
        $this->register(static function(RegisterSitemapsEvent $event): void {
            $event->registerSitemap('products', self::PRODUCTS_XML);
        });

        $xml = Plugin::getInstance()->publicFiles->sitemapMaster($this->site());

        $this->assertStringContainsString('<urlset', $xml);
        $this->assertStringNotContainsString('sitemap-products.xml', $xml);
        $this->assertStringNotContainsString('shop.example.com', $xml);
    }

    public function testIndexListedSitemapTurnsMainSitemapIntoAnIndex(): void
    {
        Event::on(Plugin::class, Plugin::EVENT_REGISTER_SITEMAP_URLS, [$this, 'pushMergedUrl']);
        $this->register(static function(RegisterSitemapsEvent $event): void {
            $event->registerSitemap('products', self::PRODUCTS_XML, listInIndex: true, lastmod: '2026-12-01T00:00:00+00:00');
        });

        $files = Plugin::getInstance()->publicFiles;
        $index = $files->sitemapMaster($this->site());

        $this->assertStringContainsString('<sitemapindex', $index);
        $this->assertStringContainsString("<loc>{$this->url('sitemap-1.xml')}</loc>", $index);
        $this->assertStringContainsString("<loc>{$this->url('sitemap-products.xml')}</loc>\n    <lastmod>2026-12-01T00:00:00+00:00</lastmod>", $index);

        $part = $files->sitemapPart($this->site(), 1);
        $this->assertNotNull($part);
        $this->assertStringContainsString('<loc>https://merged.example.com/pricing</loc>', $part);
        $this->assertStringNotContainsString('shop.example.com', $part);
    }

    public function pushMergedUrl(RegisterSitemapUrlsEvent $event): void
    {
        $event->pushUrl('https://merged.example.com/pricing');
    }

    private function register(callable $listener): void
    {
        Event::on(Plugin::class, Plugin::EVENT_REGISTER_SITEMAPS, $listener);
    }

    private function controller(): SitemapController
    {
        return new SitemapController('sitemap', Craft::$app);
    }

    private function site(): Site
    {
        return Craft::$app->getSites()->getCurrentSite();
    }

    private function url(string $path): string
    {
        return \craft\helpers\UrlHelper::siteUrl($path, null, null, $this->site()->id);
    }

    private function flushSitemapCache(): void
    {
        Plugin::getInstance()->renderCache->flush($this->site()->id, RenderCacheType::Sitemap);
    }
}
