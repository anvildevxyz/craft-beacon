<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\models\WebMcpSettings;
use anvildev\beacon\Plugin;
use anvildev\beacon\variables\BeaconVariable;
use Craft;
use craft\test\TestCase;
use ReflectionMethod;

/**
 * `craft.beacon.head()` must emit the `/webmcp.js` script tag only when
 * WebMCP is enabled for the current site.
 *
 * @group requires-craft
 */
class WebMcpHeadScriptTagTest extends TestCase
{
    public function testScriptUrlIsNullWhileWebMcpIsDisabled(): void
    {
        $siteId = Craft::$app->getSites()->getCurrentSite()->id;
        $this->saveEnabled($siteId, false);

        $this->assertNull(Plugin::getInstance()->webMcp->scriptUrl($siteId));
        $this->assertSame('', $this->renderTag());
    }

    public function testHeadEmitsTheScriptTagWhenWebMcpIsEnabled(): void
    {
        $siteId = Craft::$app->getSites()->getCurrentSite()->id;
        $this->saveEnabled($siteId, true);

        $url = Plugin::getInstance()->webMcp->scriptUrl($siteId);
        $this->assertNotNull($url);
        $this->assertStringContainsString('webmcp.js', $url);

        $tag = $this->renderTag();
        $this->assertStringContainsString('<script src="' . htmlspecialchars($url, ENT_QUOTES) . '" defer></script>', $tag);
    }

    private function saveEnabled(int $siteId, bool $enabled): void
    {
        Plugin::getInstance()->siteSettings->saveWebMcp(new WebMcpSettings(siteId: $siteId, enabled: $enabled));
    }

    private function renderTag(): string
    {
        $method = new ReflectionMethod(BeaconVariable::class, 'renderWebMcpScriptTag');
        $method->setAccessible(true);
        return $method->invoke(new BeaconVariable());
    }
}
