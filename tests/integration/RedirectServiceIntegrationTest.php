<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\elements\RedirectElement;
use anvildev\beacon\enums\RedirectType;
use anvildev\beacon\migrations\m261204_000001_redirect_source_trailing_slash;
use anvildev\beacon\models\Redirect;
use anvildev\beacon\Plugin;
use anvildev\beacon\records\RedirectRecord;
use anvildev\beacon\services\RedirectService;
use Craft;
use craft\enums\PropagationMethod;
use craft\test\TestCase;

/**
 * Fixtures must save {@see RedirectElement} instances — not bare records — so
 * propagation, status, and sortOrder stay consistent.
 *
 * @group requires-craft
 */
class RedirectServiceIntegrationTest extends TestCase
{
    public function testFindRedirectResolvesExactMatch(): void
    {
        $site = $this->siteId();
        $this->makeRedirect($site, '/old-page', '/new-page', ['statusCode' => 301]);

        $result = $this->service()->findRedirect($site, '/old-page');

        $this->assertInstanceOf(Redirect::class, $result);
        $this->assertSame('/new-page', $result->resolvedTarget);
        $this->assertSame(301, $result->statusCode);
    }

    public function testFindRedirectReturnsNullForNoMatch(): void
    {
        $site = $this->siteId();
        $this->makeRedirect($site, '/old-page', '/new-page');

        $this->assertNull($this->service()->findRedirect($site, '/nothing-here'));
    }

    public function testDisabledRedirectIsNotMatched(): void
    {
        $site = $this->siteId();
        $this->makeRedirect($site, '/disabled', '/target', ['enabled' => false]);

        $this->assertNull($this->service()->findRedirect($site, '/disabled'));
    }

    public function testRedirectToItselfIsSkipped(): void
    {
        $site = $this->siteId();
        $this->makeRedirect($site, '/self-exact', '/self-exact/');
        $this->makeRedirect($site, '^/(self-.*)/?$', '/$1', ['type' => RedirectType::Regex->value]);

        $this->assertNull($this->service()->findRedirect($site, '/self-exact'));
        $this->assertNull($this->service()->findRedirect($site, '/self-regex'));

        $this->makeRedirect($site, '^/self-(.*)$', '/other/$1', ['type' => RedirectType::Regex->value]);
        $this->assertSame('/other/new', $this->service()->findRedirect($site, '/self-new')?->resolvedTarget);
    }

    public function testTrailingSlashIsIgnored(): void
    {
        $site = $this->siteId();
        $this->makeRedirect($site, '/old-a/', '/new');
        $this->makeRedirect($site, '/old-b', '/new');
        $this->makeRedirect($site, '/old-c/*/', '/new', ['type' => RedirectType::Glob->value]);
        $this->makeRedirect($site, '/old-d/?id=5', '/new', ['qsMode' => 'match']);

        foreach (['/old-a', '/old-a/', '/old-b', '/old-b/', '/old-c/x', '/old-c/x/', '/old-d?id=5', '/old-d/?id=5'] as $uri) {
            $this->assertSame('/new', $this->service()->findRedirect($site, $uri)?->resolvedTarget, $uri);
        }
    }

    public function testRegexMatchesWithAndWithoutTheTrailingSlash(): void
    {
        $site = $this->siteId();
        $this->makeRedirect($site, '^/slash/(\d+)/$', '/news/$1', ['type' => RedirectType::Regex->value]);
        $this->makeRedirect($site, '^/no-slash$', '/new', ['type' => RedirectType::Regex->value]);

        $this->assertSame('/news/5', $this->service()->findRedirect($site, '/slash/5/')?->resolvedTarget);
        $this->assertSame('/new', $this->service()->findRedirect($site, '/no-slash/')?->resolvedTarget);
    }

    public function testRedirectToItselfDoesNotHideTheNextExactRedirect(): void
    {
        $site = $this->siteId();
        $this->makeRedirect($site, '/twice/', '/twice');
        $this->makeRedirect($site, '/twice', '/new');

        $this->assertSame('/new', $this->service()->findRedirect($site, '/twice')?->resolvedTarget);
    }

    public function testElementSourceWithTrailingSlashSurvivesTheNextSync(): void
    {
        $site = $this->siteId();
        $owner = (int) $this->makeRedirect($site, '/owner', '/x')->id;

        $this->assertSame(1, $this->service()->syncElementSources($owner, $site, '/new', ['/attached/'])['added']);
        $this->assertSame(
            ['added' => 0, 'removed' => 0, 'kept' => 1],
            $this->service()->syncElementSources($owner, $site, '/new', ['/attached/']),
        );
    }

    public function testMigrationRemovesTrailingSlashes(): void
    {
        $site = $this->siteId();
        $ids = [];
        // Save valid sources first, then write the old values as 1.8.0 stored them.
        foreach ([
            'plain' => ['/m-a/', 'exact'],
            'query' => ['/m-b/?id=5', 'exact'],
            'glob' => ['/m-c/*/', 'glob'],
            'regex' => ['^/m-d/', 'regex'],
            'root' => ['/', 'exact'],
            'working' => ['/m-e', 'exact'],
            'shadowed' => ['/m-e/', 'exact'],
            'takeover' => ['/m-g/', 'exact'],
            'victim' => ['/m-g', 'exact'],
            'disabled' => ['/m-f', 'exact'],
            'enabled' => ['/m-f/', 'exact'],
        ] as $key => [$source, $type]) {
            $ids[$key] = (int) $this->makeRedirect($site, $source, "/to-$key", [
                'type' => $type,
                'enabled' => $key !== 'disabled',
            ])->id;
            RedirectRecord::updateAll(['sourceUri' => $source], ['id' => $ids[$key]]);
        }

        ob_start();
        try {
            $migration = new m261204_000001_redirect_source_trailing_slash();
            $this->assertTrue($migration->safeUp());
            $this->assertTrue($migration->safeUp());
        } finally {
            ob_end_clean();
        }

        $sources = array_map(static fn(int $id): string => (string) RedirectRecord::findOne($id)?->sourceUri, $ids);
        $this->assertSame([
            'plain' => '/m-a',
            'query' => '/m-b?id=5',
            'glob' => '/m-c/*',
            'regex' => '^/m-d/',
            'root' => '/',
            'working' => '/m-e',
            'shadowed' => '/m-e',
            'takeover' => '/m-g',
            'victim' => '/m-g',
            'disabled' => '/m-f',
            'enabled' => '/m-f',
        ], $sources);
        $this->assertSame('/m-a', RedirectElement::find()->id($ids['plain'])->siteId($site)->one()?->title);
        $this->assertSame('/to-working', $this->service()->findRedirect($site, '/m-e')?->resolvedTarget);
        $this->assertSame('/to-victim', $this->service()->findRedirect($site, '/m-g')?->resolvedTarget);
        $this->assertSame('/to-enabled', $this->service()->findRedirect($site, '/m-f')?->resolvedTarget);
    }

    public function testNamedGroupIsACapture(): void
    {
        $site = $this->siteId();
        $this->makeRedirect($site, '^/named/(?<slug>.*)$', '/b/$1', ['type' => RedirectType::Regex->value]);

        $this->assertSame('/b/x', $this->service()->findRedirect($site, '/named/x')?->resolvedTarget);
    }

    public function testAllSitesRedirectMatchesFromAnySite(): void
    {
        $site = $this->siteId();
        $this->makeRedirect(null, '/global', '/global-target');

        $result = $this->service()->findRedirect($site, '/global');

        $this->assertInstanceOf(Redirect::class, $result);
        $this->assertSame('/global-target', $result->resolvedTarget);
    }

    public function testFindRedirectAppliesGlobCapture(): void
    {
        $site = $this->siteId();
        $this->makeRedirect($site, '/blog/*', '/news/$1', ['type' => RedirectType::Glob->value]);

        $result = $this->service()->findRedirect($site, '/blog/hello-world');

        $this->assertInstanceOf(Redirect::class, $result);
        $this->assertSame('/news/hello-world', $result->resolvedTarget);
    }

    public function testCreateAutoRedirectIsIdempotent(): void
    {
        $site = $this->siteId();
        $this->service()->createAutoRedirect($site, '/auto', '/auto-target');
        // A second call for the same source must NOT overwrite or duplicate.
        $this->service()->createAutoRedirect($site, '/auto', '/different-target');

        $count = RedirectRecord::find()->where(['sourceUri' => '/auto'])->count();
        $this->assertSame(1, (int) $count);
        $this->assertSame('/auto-target', $this->service()->findRedirect($site, '/auto')?->resolvedTarget);
    }

    public function testRecordHitIncrementsCounterAndStampsLastHit(): void
    {
        $site = $this->siteId();
        $redirect = $this->makeRedirect($site, '/hit-me', '/dest');

        $this->service()->recordHit((int) $redirect->id);
        $this->service()->recordHit((int) $redirect->id);

        $fresh = RedirectRecord::findOne($redirect->id);
        $this->assertSame(2, (int) $fresh->hits);
        $this->assertNotNull($fresh->lastHit);
    }

    public function testCountForSiteCountsOnlyThatSite(): void
    {
        $site = $this->siteId();
        $this->makeRedirect($site, '/a', '/x');
        $this->makeRedirect($site, '/b', '/y');

        $this->assertSame(2, $this->service()->countForSite($site));
    }

    public function testNextSortOrderIsMaxPlusOne(): void
    {
        $site = $this->siteId();
        // sortOrder is managed by the precedence structure (0-based, in
        // insertion order), so nextSortOrder() is always currentMax + 1.
        $this->assertSame(0, $this->service()->nextSortOrder($site));

        $this->makeRedirect($site, '/a', '/x');
        $this->assertSame(1, $this->service()->nextSortOrder($site));

        $this->makeRedirect($site, '/b', '/y');
        $this->assertSame(2, $this->service()->nextSortOrder($site));
    }

    private function service(): RedirectService
    {
        return Plugin::getInstance()->redirects;
    }

    private function siteId(): int
    {
        return Craft::$app->getSites()->getPrimarySite()->id;
    }

    /**
     * @param array{statusCode?:int, type?:string, enabled?:bool, qsMode?:string} $opts
     */
    private function makeRedirect(?int $siteId, string $source, string $target, array $opts = []): RedirectElement
    {
        $element = new RedirectElement();
        $element->propagationMethod = $siteId === null ? PropagationMethod::All : PropagationMethod::None;
        $element->siteId = $siteId ?? $this->siteId();
        $element->sourceUri = $source;
        $element->targetUri = $target;
        $element->statusCode = $opts['statusCode'] ?? 301;
        $element->type = $opts['type'] ?? RedirectType::Exact->value;
        $element->enabled = $opts['enabled'] ?? true;
        $element->queryStringMode = $opts['qsMode'] ?? 'ignore';
        $element->source = 'manual';

        $saved = Craft::$app->getElements()->saveElement($element);
        $this->assertTrue($saved, 'save redirect: ' . json_encode($element->getErrors()));

        return $element;
    }
}
