<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\fields\BeaconSeoField;
use anvildev\beacon\models\SeoMeta;
use anvildev\beacon\models\Settings;
use anvildev\beacon\Plugin;
use anvildev\beacon\variables\BeaconVariable;
use Craft;
use craft\base\FieldInterface;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Assets as AssetsField;
use craft\fields\PlainText;
use craft\fs\Local;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\models\Volume;
use craft\test\TestCase;
use DateTime;
use ReflectionObject;

/**
 * End-to-end check of the entry-type meta mapping tier (issue #61) with real
 * fields, a real section with two entry types, and a real image asset.
 *
 * @group requires-craft
 */
class EntryTypeMetaMappingIntegrationTest extends TestCase
{
    /** 1×1 transparent PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private Section $section;
    private EntryType $recipeType;
    private EntryType $collectionType;

    protected function _before(): void
    {
        parent::_before();
        $this->buildContentModel();
    }

    public function testMappedFieldsFeedTitleDescriptionImageAndSocialTypes(): void
    {
        $asset = $this->createImageAsset();
        $this->saveMapping([
            'mapRecipes' => [
                'mapRecipe' => [
                    'titleField' => 'mapHeadline',
                    'descriptionField' => 'mapSummary',
                    'imageField' => 'mapHero',
                    'ogType' => 'article',
                    'twitterCard' => 'summary_large_image',
                ],
            ],
        ]);

        $entry = $this->createEntry($this->recipeType, 'Lasagne', [
            'mapHeadline' => 'The Best Lasagne',
            'mapSummary' => 'Layers of pasta, ragù and béchamel.',
            'mapHero' => [$asset->id],
        ]);
        $meta = $this->resolveFor($entry);

        $this->assertSame('The Best Lasagne', $meta->title, 'default global template is {title}');
        $this->assertSame('entryType', $meta->sourceMap['title']);
        $this->assertSame('Layers of pasta, ragù and béchamel.', $meta->description);
        $this->assertSame('entryType', $meta->sourceMap['description']);
        $this->assertSame('article', $meta->openGraph['type']);
        $this->assertSame('summary_large_image', $meta->twitter['card']);
        $this->assertNotNull($meta->openGraph['image']);
        $this->assertStringContainsString('map-hero', (string) $meta->openGraph['image']);
    }

    public function testMappedTitleKeepsTheSectionTemplateAroundIt(): void
    {
        $this->saveSectionTitleTemplate('{title} — Recipes');
        $this->saveMapping(['mapRecipes' => ['mapRecipe' => ['titleField' => 'mapHeadline']]]);

        $entry = $this->createEntry($this->recipeType, 'Lasagne', ['mapHeadline' => 'The Best Lasagne']);

        $this->assertSame('The Best Lasagne — Recipes', $this->resolveFor($entry)->title);
    }

    public function testEmptyMappedFieldFallsBackToTheTemplates(): void
    {
        $this->saveSectionTitleTemplate('{title} — Recipes');
        $this->saveMapping(['mapRecipes' => ['mapRecipe' => ['titleField' => 'mapHeadline', 'descriptionField' => 'mapSummary']]]);

        $meta = $this->resolveFor($this->createEntry($this->recipeType, 'Lasagne', []));

        $this->assertSame('Lasagne — Recipes', $meta->title);
        $this->assertSame('section', $meta->sourceMap['title']);
        $this->assertSame('', $meta->description);
    }

    public function testPerEntrySeoFieldOverrideStillWins(): void
    {
        $this->saveMapping(['mapRecipes' => ['mapRecipe' => ['titleField' => 'mapHeadline', 'descriptionField' => 'mapSummary', 'ogType' => 'article']]]);

        $entry = $this->createEntry($this->recipeType, 'Lasagne', [
            'mapHeadline' => 'Mapped headline',
            'mapSummary' => 'Mapped summary.',
            'mapSeo' => ['title' => 'Editor title', 'description' => 'Editor description.', 'openGraph' => ['type' => 'book']],
        ]);
        $meta = $this->resolveFor($entry);

        $this->assertSame('Editor title', $meta->title);
        $this->assertSame('Editor description.', $meta->description);
        $this->assertSame('book', $meta->openGraph['type']);
    }

    public function testAnotherEntryTypeInTheSameSectionIsNotAffected(): void
    {
        $this->saveMapping(['mapRecipes' => ['mapRecipe' => ['descriptionField' => 'mapSummary', 'ogType' => 'article']]]);

        $meta = $this->resolveFor($this->createEntry($this->collectionType, 'Pasta dishes', ['mapSummary' => 'Not mapped for this type.']));

        $this->assertSame('', $meta->description);
        $this->assertSame('website', $meta->openGraph['type']);
    }

    public function testLongDescriptionIsShortenedAndMarkupIsStripped(): void
    {
        $this->saveMapping(['mapRecipes' => ['mapRecipe' => ['descriptionField' => 'mapSummary']]]);

        $long = '<p>' . str_repeat('Slow-cooked ragù with fresh pasta. ', 10) . '</p>';
        $meta = $this->resolveFor($this->createEntry($this->recipeType, 'Lasagne', ['mapSummary' => $long]));

        $this->assertLessThanOrEqual(160, mb_strlen($meta->description));
        $this->assertStringEndsWith('…', $meta->description);
        $this->assertStringNotContainsString('<p>', $meta->description);
    }

    public function testSavingSettingsDropsRowsThatAreNotAllowed(): void
    {
        $this->saveMapping(['mapRecipes' => ['mapRecipe' => ['ogType' => 'video.movie', 'twitterCard' => 'player']]]);

        $this->assertSame([], Plugin::getInstance()->settings->get()->entryTypeMetaDefaults);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function buildContentModel(): void
    {
        $headline = $this->saveField(new PlainText(['name' => 'Map Headline', 'handle' => 'mapHeadline']));
        $summary = $this->saveField(new PlainText(['name' => 'Map Summary', 'handle' => 'mapSummary', 'multiline' => true]));
        $hero = $this->saveField(new AssetsField(['name' => 'Map Hero', 'handle' => 'mapHero']));
        $seo = $this->saveField(new BeaconSeoField(['name' => 'Map SEO', 'handle' => 'mapSeo']));

        $this->recipeType = $this->saveEntryType('Map Recipe', 'mapRecipe', [$headline, $summary, $hero, $seo]);
        $this->collectionType = $this->saveEntryType('Map Collection', 'mapCollection', [$summary, $seo]);

        $site = Craft::$app->getSites()->getPrimarySite();
        $section = new Section();
        $section->name = 'Map Recipes';
        $section->handle = 'mapRecipes';
        $section->type = Section::TYPE_CHANNEL;
        $section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => $site->id,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => 'map-recipes/{slug}',
            ]),
        ]);
        $section->setEntryTypes([$this->recipeType, $this->collectionType]);
        $this->assertTrue(Craft::$app->getEntries()->saveSection($section), 'save section: ' . json_encode($section->getErrors()));
        $this->section = $section;
    }

    private function saveField(FieldInterface $field): FieldInterface
    {
        $fields = Craft::$app->getFields();
        $existing = $fields->getFieldByHandle((string) $field->handle);
        if ($existing !== null) {
            return $existing;
        }
        $this->assertTrue($fields->saveField($field), 'save field: ' . json_encode($field->getErrors()));
        return $field;
    }

    /**
     * @param list<FieldInterface> $fields
     */
    private function saveEntryType(string $name, string $handle, array $fields): EntryType
    {
        $elements = [['type' => EntryTitleField::class]];
        foreach ($fields as $field) {
            $elements[] = ['type' => CustomField::class, 'fieldUid' => $field->uid];
        }
        $layout = new FieldLayout();
        $layout->type = Entry::class;
        $layout->setTabs([['name' => 'Content', 'elements' => $elements]]);

        $entryType = new EntryType();
        $entryType->name = $name;
        $entryType->handle = $handle;
        $entryType->setFieldLayout($layout);
        $this->assertTrue(Craft::$app->getEntries()->saveEntryType($entryType), 'save entry type: ' . json_encode($entryType->getErrors()));
        return $entryType;
    }

    /**
     * @param array<string,mixed> $fieldValues
     */
    private function createEntry(EntryType $type, string $title, array $fieldValues): Entry
    {
        $entry = new Entry();
        $entry->sectionId = $this->section->id;
        $entry->typeId = $type->id;
        $entry->siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $entry->title = $title;
        $entry->slug = 'map-' . uniqid();
        $entry->enabled = true;
        $entry->postDate = new DateTime('-1 hour');
        foreach ($fieldValues as $handle => $value) {
            $entry->setFieldValue($handle, $value);
        }
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), 'save entry: ' . json_encode($entry->getErrors()));
        return $entry;
    }

    private function createImageAsset(): Asset
    {
        $dir = sys_get_temp_dir() . '/beacon-map-' . uniqid();
        mkdir($dir, 0777, true);

        $fs = new Local(['name' => 'Map FS', 'handle' => 'mapFs' . uniqid(), 'hasUrls' => true, 'url' => 'https://assets.example.test/', 'path' => $dir]);
        $this->assertTrue(Craft::$app->getFs()->saveFilesystem($fs), 'save fs: ' . json_encode($fs->getErrors()));

        $volume = new Volume(['name' => 'Map Volume', 'handle' => 'mapVolume' . uniqid(), 'fsHandle' => $fs->handle]);
        $this->assertTrue(Craft::$app->getVolumes()->saveVolume($volume), 'save volume: ' . json_encode($volume->getErrors()));

        $tmp = $dir . '-upload.png';
        file_put_contents($tmp, base64_decode(self::PNG));

        $asset = new Asset();
        $asset->tempFilePath = $tmp;
        $asset->setFilename('map-hero.png');
        $asset->newFolderId = Craft::$app->getAssets()->getRootFolderByVolumeId($volume->id)->id;
        $asset->setVolumeId($volume->id);
        $asset->avoidFilenameConflicts = true;
        $asset->setScenario(Asset::SCENARIO_CREATE);
        $this->assertTrue(Craft::$app->getElements()->saveElement($asset), 'save asset: ' . json_encode($asset->getErrors()));
        $this->assertSame(Asset::KIND_IMAGE, $asset->kind);

        return $asset;
    }

    /**
     * @param array<string,array<string,array<string,string>>> $mapping
     */
    private function saveMapping(array $mapping): void
    {
        $this->saveSettings(static fn(Settings $s) => $s->entryTypeMetaDefaults = $mapping);
    }

    private function saveSectionTitleTemplate(string $template): void
    {
        $this->saveSettings(static fn(Settings $s) => $s->sectionSeoDefaults = ['mapRecipes' => ['titleTemplate' => $template, 'descriptionTemplate' => '']]);
    }

    /**
     * Changes and saves the settings, then drops the service's cached copy
     * (save() keeps the passed object), so the next read goes through the
     * decoder, as a real request would.
     */
    private function saveSettings(callable $change): void
    {
        $settingsService = Plugin::getInstance()->settings;
        $settings = $settingsService->get();
        $change($settings);
        $settingsService->save($settings);
        $cached = (new ReflectionObject($settingsService))->getProperty('cached');
        $cached->setAccessible(true);
        $cached->setValue($settingsService, null);
    }

    private function resolveFor(Entry $entry): SeoMeta
    {
        Craft::$app->getUrlManager()->setMatchedElement($entry);
        $variable = new BeaconVariable();
        $method = (new ReflectionObject($variable))->getMethod('resolveMeta');
        $method->setAccessible(true);
        return $method->invoke($variable);
    }
}
