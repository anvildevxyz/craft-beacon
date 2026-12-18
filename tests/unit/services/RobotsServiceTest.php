<?php

namespace anvildev\beacon\tests\unit\services;

use anvildev\beacon\services\RobotsService;
use PHPUnit\Framework\TestCase;

class RobotsServiceTest extends TestCase
{
    public function testRendersBaseRulesAndSitemap(): void
    {
        $service = new RobotsService();
        $output = $service->render(
            baseUserAgentRules: [
                ['userAgent' => '*', 'disallow' => ['/admin/'], 'allow' => []],
            ],
            aiCrawlerRules: [],
            sitemapUrl: 'https://example.com/sitemap.xml',
        );

        $this->assertStringContainsString("User-agent: *\n", $output);
        $this->assertStringContainsString("Disallow: /admin/\n", $output);
        $this->assertStringContainsString("Sitemap: https://example.com/sitemap.xml\n", $output);
    }

    public function testRendersAiCrawlerRules(): void
    {
        $service = new RobotsService();
        $output = $service->render(
            baseUserAgentRules: [],
            aiCrawlerRules: [
                ['bot' => 'GPTBot', 'allow' => ['/blog/'], 'disallow' => ['/admin/']],
                ['bot' => 'ClaudeBot', 'disallow' => ['/private/']],
            ],
            sitemapUrl: null,
        );

        $this->assertStringContainsString("User-agent: GPTBot\n", $output);
        $this->assertStringContainsString("Allow: /blog/\n", $output);
        $this->assertStringContainsString("Disallow: /admin/\n", $output);
        $this->assertStringContainsString("User-agent: ClaudeBot\n", $output);
        $this->assertStringContainsString("Disallow: /private/\n", $output);
    }

    public function testRendersAllowBeforeDisallowWithinBlock(): void
    {
        $service = new RobotsService();
        $output = $service->render(
            baseUserAgentRules: [],
            aiCrawlerRules: [
                ['bot' => 'GPTBot', 'allow' => ['/a'], 'disallow' => ['/b']],
            ],
            sitemapUrl: null,
        );

        $allowPos = strpos($output, 'Allow: /a');
        $disallowPos = strpos($output, 'Disallow: /b');
        $this->assertNotFalse($allowPos);
        $this->assertNotFalse($disallowPos);
        $this->assertLessThan($disallowPos, $allowPos);
    }

    public function testNoSitemapLineWhenUrlNull(): void
    {
        $service = new RobotsService();
        $output = $service->render([], [], null);
        $this->assertStringNotContainsString('Sitemap:', $output);
    }

    public function testRendersContentSignalLines(): void
    {
        $service = new RobotsService();
        $output = $service->render(
            baseUserAgentRules: [],
            aiCrawlerRules: [],
            sitemapUrl: null,
            contentSignalLines: ['# AI content-usage signals', 'User-agent: *', 'Content-Signal: ai-train=no'],
        );

        $this->assertStringContainsString("Content-Signal: ai-train=no\n", $output);
        $this->assertStringContainsString('# AI content-usage signals', $output);
    }

    public function testNoContentSignalBlockWhenEmpty(): void
    {
        $service = new RobotsService();
        $output = $service->render([], [], null, []);
        $this->assertStringNotContainsString('Content-Signal:', $output);
    }

    public function testRendersExtraSitemapLinesAfterTheMainOne(): void
    {
        $output = (new RobotsService())->render(
            baseUserAgentRules: [['userAgent' => '*', 'allow' => [], 'disallow' => []]],
            aiCrawlerRules: [],
            sitemapUrl: 'https://example.com/sitemap.xml',
            extraSitemapUrls: ['https://example.com/sitemap-products.xml', "https://example.com/sitemap-x.xml\nDisallow: /"],
        );

        $this->assertStringEndsWith(
            "\nSitemap: https://example.com/sitemap.xml\n"
            . "Sitemap: https://example.com/sitemap-products.xml\n"
            . "Sitemap: https://example.com/sitemap-x.xmlDisallow: /\n",
            $output,
        );
    }

    public function testRendersExtraSitemapLinesWithoutTheMainOne(): void
    {
        $output = (new RobotsService())->render(
            baseUserAgentRules: [['userAgent' => '*', 'allow' => [], 'disallow' => []]],
            aiCrawlerRules: [],
            sitemapUrl: null,
            extraSitemapUrls: ['https://example.com/sitemap-products.xml'],
        );

        $this->assertStringEndsWith("User-agent: *\n\nSitemap: https://example.com/sitemap-products.xml\n", $output);
        $this->assertSame(1, substr_count($output, 'Sitemap:'));
    }
}
