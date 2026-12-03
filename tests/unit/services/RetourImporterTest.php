<?php

namespace anvildev\beacon\tests\unit\services;

use anvildev\beacon\enums\RedirectQueryStringMode;
use anvildev\beacon\enums\RedirectType;
use anvildev\beacon\services\RetourImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Covers the DB-free conversion of a Retour row into a Beacon rule.
 */
class RetourImporterTest extends TestCase
{
    private const SITES = [
        ['id' => 1, 'host' => 'example.com', 'prefix' => ''],
        ['id' => 2, 'host' => 'example.com', 'prefix' => '/de'],
        ['id' => 3, 'host' => 'example.org', 'prefix' => ''],
    ];

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|string
     */
    private function convert(array $row, bool $preserve = false, bool $resolveSites = true): array|string
    {
        return (new ReflectionMethod(RetourImporter::class, 'convert'))->invoke(null, $row + [
            'id' => 1,
            'siteId' => 1,
            'enabled' => 1,
            'redirectSrcUrlParsed' => '/old',
            'redirectSrcMatch' => 'pathonly',
            'redirectMatchType' => 'exactmatch',
            'redirectDestUrl' => '/new',
            'redirectHttpCode' => 301,
        ], self::SITES, [
            'preserveQueryString' => $preserve,
            'alwaysStripQueryString' => false,
            'resolveCraftSites' => $resolveSites,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function rule(array $row, bool $preserve = false, bool $resolveSites = true): array
    {
        $rule = $this->convert($row, $preserve, $resolveSites);
        $this->assertIsArray($rule, is_string($rule) ? $rule : '');
        return $rule;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string> $targets
     */
    #[DataProvider('convertedRules')]
    public function testConvertsRule(array $row, string $source, array $targets): void
    {
        $rule = $this->rule($row);

        $this->assertSame($source, $rule['sourceUri']);
        $this->assertSame($targets, $rule['targets']);
        $this->assertSame([], $rule['warnings']);
    }

    /** @return array<string, array{array<string, mixed>, string, array<int, string>}> */
    public static function convertedRules(): array
    {
        $regex = ['redirectMatchType' => 'regexmatch'];
        $full = ['redirectSrcMatch' => 'fullurl'];
        return [
            'plain' => [[], '/old', [1 => '/new']],
            'trailing slash' => [['redirectSrcUrlParsed' => '/old/'], '/old', [1 => '/new']],
            'asterisk stays exact' => [['redirectSrcUrlParsed' => '/a*b'], '/a*b', [1 => '/new']],
            'all sites' => [['siteId' => null], '/old', [1 => '/new', 2 => '/de/new', 3 => '/new']],
            'site prefix' => [['siteId' => 2, 'redirectSrcUrlParsed' => '/de/old'], '/old', [2 => '/de/new']],
            'site prefix selects the site' => [['siteId' => null, 'redirectSrcUrlParsed' => '/de/old'], '/old', [2 => '/de/new']],
            'similar prefix' => [['siteId' => 2, 'redirectSrcUrlParsed' => '/demo'], '/demo', [2 => '/de/new']],
            'full URL' => [$full + ['siteId' => null, 'redirectSrcUrlParsed' => 'https://example.com/old'], '/old', [1 => '/new']],
            'full URL with prefix' => [$full + ['siteId' => null, 'redirectSrcUrlParsed' => 'https://example.com/de/old'], '/old', [2 => '/new']],
            'regex' => [$regex + ['redirectSrcUrlParsed' => '^\/old\/(.*)$', 'redirectDestUrl' => '/new/\1'], '(?i)^/old(?:/(.*))?$', [1 => '/new/$1']],
            'regex with two wildcards' => [$regex + ['redirectSrcUrlParsed' => '^/two/(.*)/(.*)$', 'redirectDestUrl' => '/n/$2/$1'], '(?i)^/two/(.*)/(.*)$', [1 => '/n/$2/$1']],
            'regex with a group before the wildcard' => [$regex + ['redirectSrcUrlParsed' => '^/i/(\d+)/(.*)$'], '(?i)^/i/(\d+)/(.*)$', [1 => '/new']],
            'regex that starts with a class' => [$regex + ['siteId' => 2, 'redirectSrcUrlParsed' => '^/[0-9]{4}$'], '(?i)^/[0-9]{4}$', [2 => '/de/new']],
            'regex with slash before the query' => [$regex + ['redirectSrcUrlParsed' => '^/old/\?id=5$'], '(?i)^/old/?\?id=5$', [1 => '/new']],
            'regex with relative target' => [$regex + ['siteId' => 2, 'redirectSrcUrlParsed' => '^/old$', 'redirectDestUrl' => 'new'], '(?i)^/old$', [2 => '/de/new']],
            'target on another site' => [['siteId' => 3, 'redirectDestUrl' => '/de/new'], '/old', [3 => '/de/new']],
            'loop on one site only' => [['siteId' => null, 'redirectDestUrl' => '/de/old'], '/old', [1 => '/de/old', 3 => '/de/old']],
            'regex with prefix and slash' => [$regex + ['siteId' => 2, 'redirectSrcUrlParsed' => '^/de/old/$'], '(?i)^/old/?$', [2 => '/de/new']],
            'absolute target' => [['siteId' => 2, 'redirectDestUrl' => 'https://other.test/x'], '/old', [2 => 'https://other.test/x']],
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    #[DataProvider('rejectedRules')]
    public function testRejectsRule(array $row, string $reason): void
    {
        $result = $this->convert($row);

        $this->assertIsString($result);
        $this->assertStringContainsString($reason, $result);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function rejectedRules(): array
    {
        return [
            'disabled' => [['enabled' => 0], 'disabled'],
            'gone' => [['redirectHttpCode' => 410], '410'],
            'custom match type' => [['redirectMatchType' => 'other'], 'match type'],
            'deleted site' => [['siteId' => 99], 'does not exist'],
            'foreign domain' => [['redirectSrcMatch' => 'fullurl', 'redirectSrcUrlParsed' => 'https://foreign.test/old'], 'domain'],
            'full URL regex' => [['redirectSrcMatch' => 'fullurl', 'redirectMatchType' => 'regexmatch'], 'full URL'],
            'reference tag' => [['redirectDestUrl' => '/{entry:1:url}'], 'reference tag'],
            'slash removal regex' => [['redirectMatchType' => 'regexmatch', 'redirectSrcUrlParsed' => '^/(.*)/$', 'redirectDestUrl' => '/$1'], 'trailing slash'],
            'slash loop' => [['redirectDestUrl' => '/old/'], 'itself'],
        ];
    }

    public function testPartialRegexGetsWarning(): void
    {
        foreach (['^/old-blog', '/old/(.*)$'] as $source) {
            $rule = $this->rule(['redirectMatchType' => 'regexmatch', 'redirectSrcUrlParsed' => $source]);

            $this->assertCount(1, $rule['warnings'], $source);
        }
    }

    public function testRegexThatCanMatchSitePrefixGetsWarning(): void
    {
        $rule = $this->rule(['siteId' => null, 'redirectMatchType' => 'regexmatch', 'redirectSrcUrlParsed' => '^/(de|en)/old$']);

        $this->assertCount(1, $rule['warnings']);
    }

    public function testRegexWildcardKeepsQueryString(): void
    {
        $rule = $this->rule(['redirectMatchType' => 'regexmatch', 'redirectSrcUrlParsed' => '^/shop/(.*)$', 'redirectDestUrl' => '/store/$1']);

        $this->assertSame(RedirectQueryStringMode::Preserve, $rule['queryStringMode']);
    }

    public function testQueryStringModeFollowsSourceAndSettings(): void
    {
        $this->assertSame(RedirectQueryStringMode::Ignore, $this->rule([])['queryStringMode']);
        $this->assertSame(RedirectQueryStringMode::Preserve, $this->rule([], preserve: true)['queryStringMode']);

        foreach (['^/old[?]id=5$', '^/old.php.*id=5$', '^/old\\?id$'] as $source) {
            $rule = $this->rule(['redirectMatchType' => 'regexmatch', 'redirectSrcUrlParsed' => $source]);
            $this->assertSame(RedirectQueryStringMode::Match, $rule['queryStringMode'], $source);
        }
        $this->assertSame('/old?q=foo%20b%C3%A4r', $this->rule(['redirectSrcUrlParsed' => '/old?q=foo bär'])['sourceUri']);

        $rule = $this->rule(['redirectSrcUrlParsed' => '/old/?id=5'], preserve: true);
        $this->assertSame('/old?id=5', $rule['sourceUri']);
        $this->assertSame(RedirectQueryStringMode::Match, $rule['queryStringMode']);
        $this->assertSame(RedirectType::Exact, $rule['type']);
    }

    public function testTargetStaysWhenRetourDoesNotResolveSites(): void
    {
        $this->assertSame([2 => '/new'], $this->rule(['siteId' => 2], resolveSites: false)['targets']);
    }
}
