<?php

namespace anvildev\beacon\tests\unit\variables;

use anvildev\beacon\variables\BeaconVariable;
use PHPUnit\Framework\TestCase;

/**
 * The deprecated `BeaconVariable::isHomepageEntryUri()` keeps its behavior:
 * homepage-style URIs ('', '/', '__home__') get no `.md` URL, because
 * `https://example.com.md` is a different domain. `GeoMarkdownExportService::markdownUrl()`
 * uses `/geo/export?id=…` for them.
 */
class BeaconVariableHomepageMdTest extends TestCase
{
    public function testEmptyUriIsHomepage(): void
    {
        $this->assertTrue(BeaconVariable::isHomepageEntryUri(''));
    }

    public function testSlashUriIsHomepage(): void
    {
        $this->assertTrue(BeaconVariable::isHomepageEntryUri('/'));
    }

    public function testHomeTokenIsHomepage(): void
    {
        $this->assertTrue(BeaconVariable::isHomepageEntryUri('__home__'));
    }

    public function testNonEmptyUriIsNotHomepage(): void
    {
        $this->assertFalse(BeaconVariable::isHomepageEntryUri('blog/post-1'));
        $this->assertFalse(BeaconVariable::isHomepageEntryUri('docs/quickstart'));
        $this->assertFalse(BeaconVariable::isHomepageEntryUri('about'));
    }

    public function testUriOfOnlySlashesIsHomepage(): void
    {
        
        
        $this->assertTrue(BeaconVariable::isHomepageEntryUri('///'));
    }
}
