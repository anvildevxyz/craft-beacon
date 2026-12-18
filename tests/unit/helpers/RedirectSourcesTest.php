<?php

namespace anvildev\beacon\tests\unit\helpers;

use anvildev\beacon\helpers\RedirectSources;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RedirectSourcesTest extends TestCase
{
    #[DataProvider('sources')]
    public function testNormalize(string $source, string $type, string $expected): void
    {
        $this->assertSame($expected, RedirectSources::normalize($source, $type));
    }

    /** @return array<string, array{string, string, string}> */
    public static function sources(): array
    {
        return [
            'trailing slash' => ['/old/', 'exact', '/old'],
            'no leading slash' => ['old/', 'exact', '/old'],
            'root' => ['/', 'exact', '/'],
            'root with query' => ['/?id=5', 'exact', '/?id=5'],
            'query' => ['/old/?id=5', 'exact', '/old?id=5'],
            'slash in query' => ['/old?next=/a/', 'exact', '/old?next=/a/'],
            'glob' => ['/old/*/', 'glob', '/old/*'],
            'regex' => ['^/old/', 'regex', '^/old/'],
            'absolute URL' => ['https://example.com/old/', 'exact', 'https://example.com/old/'],
            'custom type' => ['/old/', 'custom', '/old/'],
            'empty' => [' ', 'exact', ''],
        ];
    }
}
