<?php

namespace anvildev\beacon\tests\unit\events;

use anvildev\beacon\events\RegisterSitemapsEvent;
use anvildev\beacon\Plugin;
use anvildev\beacon\services\SitemapService;
use craft\models\Site;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Stringable;
use yii\base\Event;

class RegisterSitemapsEventTest extends TestCase
{
    protected function tearDown(): void
    {
        Event::off(Plugin::class, Plugin::EVENT_REGISTER_SITEMAPS);
        parent::tearDown();
    }

    public function testRegistersSitemapWithDefaults(): void
    {
        $event = new RegisterSitemapsEvent(new Site());
        $event->registerSitemap('products', '<urlset/>');

        $sitemaps = $event->getSitemaps();
        $this->assertSame(['products'], array_keys($sitemaps));
        $this->assertSame('products', $sitemaps['products']->handle);
        $this->assertTrue($sitemaps['products']->listInRobots);
        $this->assertFalse($sitemaps['products']->listInIndex);
        $this->assertNull($sitemaps['products']->lastmod);
    }

    public function testLastRegistrationOfAHandleWins(): void
    {
        $event = new RegisterSitemapsEvent(new Site());
        $event->registerSitemap('products', '<first/>');
        $event->registerSitemap('products', '<second/>', listInRobots: false);

        $sitemaps = $event->getSitemaps();
        $this->assertCount(1, $sitemaps);
        $this->assertFalse($sitemaps['products']->listInRobots);
        $this->assertSame('<second/>', $sitemaps['products']->render(new Site()));
    }

    public function testBlankLastmodBecomesNull(): void
    {
        $event = new RegisterSitemapsEvent(new Site());
        $event->registerSitemap('empty', '<urlset/>', lastmod: '');
        $event->registerSitemap('blank', '<urlset/>', lastmod: '  ');

        $this->assertNull($event->getSitemaps()['empty']->lastmod);
        $this->assertNull($event->getSitemaps()['blank']->lastmod);
    }

    #[DataProvider('invalidHandles')]
    public function testRejectsInvalidHandle(string $handle): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new RegisterSitemapsEvent(new Site()))->registerSitemap($handle, '<urlset/>');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidHandles(): array
    {
        return [
            'empty' => [''],
            'digits only (chunk route)' => ['2'],
            'starts with digit' => ['2products'],
            'uppercase' => ['Products'],
            'path separator' => ['a/b'],
            'regex metacharacter' => ['a|b'],
            'too long' => [str_repeat('a', 65)],
            'reserved news' => ['news'],
            'reserved images' => ['images'],
            'reserved videos' => ['videos'],
        ];
    }

    public function testClosureBodyRunsOnlyOnRenderAndReceivesSite(): void
    {
        $calls = 0;
        $site = new Site(['handle' => 'de']);
        $event = new RegisterSitemapsEvent($site);
        $event->registerSitemap('products', static function(Site $s) use (&$calls): string {
            $calls++;
            return "<urlset site=\"{$s->handle}\"/>";
        });

        $this->assertSame(0, $calls);
        $this->assertSame('<urlset site="de"/>', $event->getSitemaps()['products']->render($site));
        $this->assertSame(1, $calls);
    }

    public function testNullOrEmptyBodyRendersNull(): void
    {
        $event = new RegisterSitemapsEvent(new Site());
        $event->registerSitemap('empty', '');
        $event->registerSitemap('none', static fn(Site $s): ?string => null);

        $this->assertNull($event->getSitemaps()['empty']->render(new Site()));
        $this->assertNull($event->getSitemaps()['none']->render(new Site()));
    }

    public function testStringableBodyIsCastToString(): void
    {
        $event = new RegisterSitemapsEvent(new Site());
        $event->registerSitemap('markup', static fn(Site $s): Stringable => new class() implements Stringable {
            public function __toString(): string
            {
                return '<urlset/>';
            }
        });

        $this->assertSame('<urlset/>', $event->getSitemaps()['markup']->render(new Site()));
    }

    public function testServiceReturnsNothingWhenAListenerThrows(): void
    {
        Event::on(Plugin::class, Plugin::EVENT_REGISTER_SITEMAPS, static function(RegisterSitemapsEvent $event): void {
            $event->registerSitemap('Invalid Handle', '<urlset/>');
        });

        $this->assertSame([], (new SitemapService())->customSitemaps(new Site()));
    }

    public function testServiceReturnsNothingWithoutListeners(): void
    {
        $this->assertSame([], (new SitemapService())->customSitemaps(new Site()));
    }

    public function testServiceCollectsSitemapsFromListenersForTheSite(): void
    {
        Event::on(Plugin::class, Plugin::EVENT_REGISTER_SITEMAPS, static function(RegisterSitemapsEvent $event): void {
            $event->registerSitemap('catalog-' . $event->site->handle, '<urlset/>');
        });

        $sitemaps = (new SitemapService())->customSitemaps(new Site(['handle' => 'en']));

        $this->assertSame(['catalog-en'], array_keys($sitemaps));
    }
}
