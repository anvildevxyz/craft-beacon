<?php

namespace anvildev\beacon\tests\_support;

use anvildev\beacon\console\controllers\MarkdownController;
use anvildev\beacon\fields\BeaconSeoField;
use anvildev\beacon\Plugin;
use Craft;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use DateTime;

/**
 * Entries with URLs (`guides/{slug}`) and a Beacon SEO field, for integration
 * tests of the Markdown export URL. Use in a `craft\test\TestCase`.
 *
 * Call {@see self::enableGeoMarkdown()} in `_before()` and
 * {@see self::restoreGeoMarkdownSettings()} in `_after()`: the settings model is
 * shared by the app, and a test transaction does not roll it back.
 */
trait MarkdownEntryFixtures
{
    /** @var array<string, mixed> */
    private array $originalGeoMarkdownSettings = [];

    private function enableGeoMarkdown(): void
    {
        $settings = Plugin::getInstance()->settings->get();
        foreach (['geoMarkdownEnabled', 'geoMarkdownMdSuffixEnabled', 'geoMarkdownSectionAllowlist', 'geoProvenanceSchemaEnabled'] as $key) {
            $this->originalGeoMarkdownSettings[$key] = $settings->$key;
        }
        $settings->geoMarkdownEnabled = true;
        $settings->geoMarkdownMdSuffixEnabled = true;
        $settings->geoMarkdownSectionAllowlist = [];
    }

    private function restoreGeoMarkdownSettings(): void
    {
        $settings = Plugin::getInstance()->settings->get();
        foreach ($this->originalGeoMarkdownSettings as $key => $value) {
            $settings->$key = $value;
        }
        Craft::$app->getUrlManager()->setMatchedElement(null);
    }

    /**
     * @param array<string, mixed> $seoValue
     */
    private function createGuideEntry(string $slug, array $seoValue = [], ?DateTime $postDate = null, bool $enabled = true): Entry
    {
        $section = Craft::$app->getEntries()->getSectionByHandle('mdGuides') ?? $this->createGuideSection();

        $entry = new Entry();
        $entry->sectionId = $section->id;
        $entry->typeId = $section->getEntryTypes()[0]->id;
        $entry->siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $entry->title = ucwords(str_replace('-', ' ', $slug));
        $entry->slug = $slug;
        $entry->enabled = $enabled;
        $entry->postDate = $postDate ?? new DateTime('-1 hour');
        $entry->setFieldValue('seo', $seoValue);
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), 'save entry: ' . json_encode($entry->getErrors()));

        return $entry;
    }

    private function createGuideSection(): Section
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
        $entryType->name = 'Markdown Guide';
        $entryType->handle = 'mdGuide';
        $layout = new FieldLayout();
        $layout->type = Entry::class;
        $layout->setTabs([[
            'name' => 'Content',
            'elements' => [['type' => CustomField::class, 'fieldUid' => $field->uid]],
        ]]);
        $entryType->setFieldLayout($layout);
        $this->assertTrue($entries->saveEntryType($entryType), 'save entry type: ' . json_encode($entryType->getErrors()));

        $section = new Section();
        $section->name = 'Markdown Guides';
        $section->handle = 'mdGuides';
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

    /**
     * Runs `beacon/markdown/generate --sync` and drops its output.
     */
    private function runGenerate(?string $section = null, ?int $limit = null, string $type = 'entries'): void
    {
        $controller = new MarkdownController('markdown', Plugin::getInstance());
        $controller->sync = true;
        $controller->type = $type;
        $controller->section = $section;
        $controller->limit = $limit;
        ob_start();
        try {
            $controller->actionGenerate();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * @return array<string,mixed>|null
     */
    private function storedRow(Entry $entry): ?array
    {
        return Plugin::getInstance()->geoMarkdownStore->find((int) $entry->siteId, (int) $entry->id);
    }
}
