<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\fields\BeaconSeoField;
use anvildev\beacon\Plugin;
use anvildev\beacon\variables\BeaconVariable;
use Craft;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\UrlHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\Section;
use craft\models\Section_SiteSettings;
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
    /** @var array<string, mixed> */
    private array $originalSettings = [];

    protected function _before(): void
    {
        parent::_before();
        $settings = Plugin::getInstance()->settings->get();
        foreach (['geoMarkdownEnabled', 'geoMarkdownMdSuffixEnabled', 'geoMarkdownSectionAllowlist'] as $key) {
            $this->originalSettings[$key] = $settings->$key;
        }
        $settings->geoMarkdownEnabled = true;
        $settings->geoMarkdownMdSuffixEnabled = true;
        $settings->geoMarkdownSectionAllowlist = [];
    }

    protected function _after(): void
    {
        $settings = Plugin::getInstance()->settings->get();
        foreach ($this->originalSettings as $key => $value) {
            $settings->$key = $value;
        }
        Craft::$app->getUrlManager()->setMatchedElement(null);
        parent::_after();
    }

    public function testMarkdownUrlAddsMdSuffixToTheEntryUrl(): void
    {
        $entry = $this->createEntry('guide-to-geo');

        // The test site has no pretty URLs (`index.php?p=`): the `.md` goes on the URI, not after `index.php`.
        $this->assertSame(UrlHelper::siteUrl('guides/guide-to-geo.md'), (new BeaconVariable())->markdownUrl($entry));
        $this->assertStringEndsWith('guides/guide-to-geo.md', (string) (new BeaconVariable())->markdownUrl($entry));
    }

    public function testMarkdownUrlUsesGeoExportWhenTheSuffixIsOff(): void
    {
        Plugin::getInstance()->settings->get()->geoMarkdownMdSuffixEnabled = false;
        $entry = $this->createEntry('guide-to-geo');

        $url = (string) (new BeaconVariable())->markdownUrl($entry);
        $this->assertStringContainsString('geo/export', $url);
        $this->assertStringContainsString('id=' . $entry->id, $url);
    }

    public function testMarkdownUrlIsNullWhenBeaconDoesNotExportTheEntry(): void
    {
        $variable = new BeaconVariable();
        $this->assertNull($variable->markdownUrl($this->createEntry('hidden', ['robots' => ['noindex' => true]])), 'noindex');
        $this->assertNull($variable->markdownUrl($this->createEntry('later', postDate: new DateTime('+1 day'))), 'not live yet');

        $entry = $this->createEntry('outside-allowlist');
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
        $entry = $this->createEntry('guide-to-geo');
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
        $entry = $this->createEntry('current-page');
        Craft::$app->getUrlManager()->setMatchedElement($entry);

        $this->assertSame((new BeaconVariable())->markdownUrl($entry), (new BeaconVariable())->markdownUrl());
    }

    public function testProviderLinksCarryTheTranslatedDefaultPromptWithTheMarkdownUrl(): void
    {
        $entry = $this->createEntry('guide-to-geo');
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
        $entry = $this->createEntry('guide-to-geo');
        $variable = new BeaconVariable();
        $markdownUrl = (string) $variable->markdownUrl($entry);

        $this->assertSame(
            'https://claude.ai/new?q=' . rawurlencode("Explain {$markdownUrl} to a beginner."),
            $variable->claudeUrl($entry, 'Explain {url} to a beginner.'),
        );
    }

    /**
     * @param array<string, mixed> $seoValue
     */
    private function createEntry(string $slug, array $seoValue = [], ?DateTime $postDate = null): Entry
    {
        $section = Craft::$app->getEntries()->getSectionByHandle('aiChatGuides') ?? $this->createSection();

        $entry = new Entry();
        $entry->sectionId = $section->id;
        $entry->typeId = $section->getEntryTypes()[0]->id;
        $entry->siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $entry->title = ucwords(str_replace('-', ' ', $slug));
        $entry->slug = $slug;
        $entry->enabled = true;
        $entry->postDate = $postDate ?? new DateTime('-1 hour');
        $entry->setFieldValue('seo', $seoValue);
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), 'save entry: ' . json_encode($entry->getErrors()));

        return $entry;
    }

    private function createSection(): Section
    {
        $fields = Craft::$app->getFields();
        $field = $fields->getFieldByHandle('seo');
        if (!$field instanceof BeaconSeoField) {
            $field = new BeaconSeoField();
            $field->name = 'SEO';
            $field->handle = 'seo';
            $this->assertTrue($fields->saveField($field), 'save field: ' . json_encode($field->getErrors()));
        }

        $entries = Craft::$app->getEntries();
        $entryType = new EntryType();
        $entryType->name = 'AI Chat Guide';
        $entryType->handle = 'aiChatGuide';
        $layout = new FieldLayout();
        $layout->type = Entry::class;
        $layout->setTabs([[
            'name' => 'Content',
            'elements' => [['type' => CustomField::class, 'fieldUid' => $field->uid]],
        ]]);
        $entryType->setFieldLayout($layout);
        $this->assertTrue($entries->saveEntryType($entryType), 'save entry type: ' . json_encode($entryType->getErrors()));

        $section = new Section();
        $section->name = 'AI Chat Guides';
        $section->handle = 'aiChatGuides';
        $section->type = Section::TYPE_CHANNEL;
        $section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => 'guides/{slug}',
                'template' => '_entry',
            ]),
        ]);
        $section->setEntryTypes([$entryType]);
        $this->assertTrue($entries->saveSection($section), 'save section: ' . json_encode($section->getErrors()));

        return $section;
    }
}
