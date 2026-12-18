<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\Plugin;
use anvildev\beacon\tests\_support\MarkdownEntryFixtures;
use anvildev\beacon\variables\BeaconVariable;
use Craft;
use craft\helpers\UrlHelper;
use craft\test\TestCase;
use DateTime;

/**
 * `craft.beacon.markdownUrl()` and the AI chat deep links (#60) follow the
 * same rules as the Markdown export itself.
 *
 * @group requires-craft
 */
class AiChatLinksIntegrationTest extends TestCase
{
    use MarkdownEntryFixtures;

    protected function _before(): void
    {
        parent::_before();
        $this->enableGeoMarkdown();
    }

    protected function _after(): void
    {
        $this->restoreGeoMarkdownSettings();
        parent::_after();
    }

    public function testMarkdownUrlAddsMdSuffixToTheEntryUrl(): void
    {
        $entry = $this->createGuideEntry('guide-to-geo');

        // The test site has no pretty URLs (`index.php?p=`): the `.md` goes on the URI, not after `index.php`.
        $this->assertSame(UrlHelper::siteUrl('guides/guide-to-geo.md'), (new BeaconVariable())->markdownUrl($entry));
        $this->assertStringEndsWith('guides/guide-to-geo.md', (string) (new BeaconVariable())->markdownUrl($entry));
    }

    public function testMarkdownUrlUsesGeoExportWhenTheSuffixIsOff(): void
    {
        Plugin::getInstance()->settings->get()->geoMarkdownMdSuffixEnabled = false;
        $entry = $this->createGuideEntry('guide-to-geo');

        $url = (string) (new BeaconVariable())->markdownUrl($entry);
        $this->assertStringContainsString('geo/export', $url);
        $this->assertStringContainsString('id=' . $entry->id, $url);
    }

    public function testMarkdownUrlIsNullWhenBeaconDoesNotExportTheEntry(): void
    {
        $variable = new BeaconVariable();
        $this->assertNull($variable->markdownUrl($this->createGuideEntry('hidden', ['robots' => ['noindex' => true]])), 'noindex');
        $this->assertNull($variable->markdownUrl($this->createGuideEntry('later', postDate: new DateTime('+1 day'))), 'not live yet');

        $entry = $this->createGuideEntry('outside-allowlist');
        Plugin::getInstance()->settings->get()->geoMarkdownSectionAllowlist = ['blog'];
        $this->assertNull($variable->markdownUrl($entry), 'section not in allowlist');

        Plugin::getInstance()->settings->get()->geoMarkdownSectionAllowlist = [];
        Plugin::getInstance()->settings->get()->geoMarkdownEnabled = false;
        $this->assertNull($variable->markdownUrl($entry), 'GEO Markdown off');
        $this->assertNull($variable->claudeUrl($entry), 'no chat link without a Markdown URL');
    }

    public function testMarkdownUrlIsNullForElementTypesTheExportRoutesDoNotServe(): void
    {
        $user = Craft::$app->getUsers()->getUserById(1) ?? new \craft\elements\User();

        $this->assertNull((new BeaconVariable())->markdownUrl($user));
        $this->assertNull((new BeaconVariable())->chatGptUrl($user));
    }

    public function testDefaultPromptUsesTheLanguageOfTheElementsSite(): void
    {
        $entry = $this->createGuideEntry('guide-to-geo');
        $site = $entry->getSite();
        $originalLanguage = $site->language;
        $site->language = 'de';
        try {
            $url = (string) (new BeaconVariable())->claudeUrl($entry);
        } finally {
            $site->language = $originalLanguage;
        }

        $this->assertStringContainsString(rawurlencode('und fasse den Inhalt zusammen.'), $url);
    }

    public function testDefaultsToTheMatchedElementOfTheCurrentPage(): void
    {
        $entry = $this->createGuideEntry('current-page');
        Craft::$app->getUrlManager()->setMatchedElement($entry);

        $this->assertSame((new BeaconVariable())->markdownUrl($entry), (new BeaconVariable())->markdownUrl());
    }

    public function testProviderLinksCarryTheTranslatedDefaultPromptWithTheMarkdownUrl(): void
    {
        $entry = $this->createGuideEntry('guide-to-geo');
        $variable = new BeaconVariable();
        $markdownUrl = (string) $variable->markdownUrl($entry);
        $query = rawurlencode("Read {$markdownUrl} and summarize it.");

        $this->assertSame('https://chatgpt.com/?q=' . $query, $variable->chatGptUrl($entry));
        $this->assertSame('https://claude.ai/new?q=' . $query, $variable->claudeUrl($entry));
        $this->assertSame('https://www.perplexity.ai/search?q=' . $query, $variable->perplexityUrl($entry));
        $this->assertSame($variable->claudeUrl($entry), $variable->aiChatUrl('Claude', $entry));
    }

    public function testCustomPromptReplacesTheDefault(): void
    {
        $entry = $this->createGuideEntry('guide-to-geo');
        $variable = new BeaconVariable();
        $markdownUrl = (string) $variable->markdownUrl($entry);

        $this->assertSame(
            'https://claude.ai/new?q=' . rawurlencode("Explain {$markdownUrl} to a beginner."),
            $variable->claudeUrl($entry, 'Explain {url} to a beginner.'),
        );
    }
}
