<?php

namespace anvildev\beacon\tests\unit\services;

use anvildev\beacon\services\GeoMarkdownExportService;
use PHPUnit\Framework\TestCase;

class GeoMarkdownUrlHelpersTest extends TestCase
{
    public function testHomepageUris(): void
    {
        foreach (['', '/', '//', '__home__'] as $uri) {
            $this->assertTrue(GeoMarkdownExportService::isHomepageUri($uri), "'{$uri}' is the homepage");
        }
        foreach (['about', 'blog/post', '__home__/x'] as $uri) {
            $this->assertFalse(GeoMarkdownExportService::isHomepageUri($uri), "'{$uri}' is not the homepage");
        }
    }
}
