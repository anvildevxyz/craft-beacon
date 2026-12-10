<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\enums\RenderCacheType;
use anvildev\beacon\models\LlmsSettings;
use anvildev\beacon\controllers\SeoFieldController;
use anvildev\beacon\helpers\EntryTypeMetaMapping;
use anvildev\beacon\helpers\SeoFieldReader;
use anvildev\beacon\fields\BeaconSeoField;
use anvildev\beacon\models\SeoMeta;
use anvildev\beacon\models\Settings;
use anvildev\beacon\Plugin;
use anvildev\beacon\records\SettingsRecord;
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
use craft\helpers\FileHelper;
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

    /** @var list<string> Temp files and folders to delete after the test. */
    private array $tempPaths = [];

    protected function _before(): void
    {
        parent::_before();
        $this->buildContentModel();
    }

    protected function _after(): void
    {
        foreach (array_reverse($this->tempPaths) as $path) {
            if (is_dir($path)) {
                FileHelper::removeDirectory($path);
            } elseif (is_file($path)) {
                @unlink($path);
            }
        }
        $this->tempPaths = [];
        // The DB rollback does not reach the settings caches; a stale
        // defaultSocialImageId would break the next test's settings save.
        $this->clearSettingsCache();
        parent::_after();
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

    public function testSvgIsSkippedForTheSocialImage(): void
    {
        $svg = $this->createImageAsset('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>');
        $png = $this->createImageAsset();
        $this->saveMapping(['mapRecipes' => ['mapRecipe' => ['imageField' => 'mapHero']]]);

        $meta = $this->resolveFor($this->createEntry($this->recipeType, 'Lasagne', ['mapHero' => [$svg->id, $png->id]]));

        $this->assertStringContainsString('map-hero', (string) ($meta->openGraph['image'] ?? ''));
    }

    public function testUnusableEntryImageFallsBackToTheMappedImage(): void
    {
        $svg = $this->createImageAsset('entry.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>');
        $png = $this->createImageAsset();
        $this->saveMapping(['mapRecipes' => ['mapRecipe' => ['imageField' => 'mapHero']]]);

        $meta = $this->resolveFor($this->createEntry($this->recipeType, 'Lasagne', [
            'mapHero' => [$png->id],
            'mapSeo' => ['ogImageId' => $svg->id],
        ]));

        $this->assertStringContainsString('map-hero', (string) ($meta->openGraph['image'] ?? ''));
    }

    public function testLongMappedTitleIsShortened(): void
    {
        $this->saveMapping(['mapRecipes' => ['mapRecipe' => ['titleField' => 'mapHeadline']]]);

        $meta = $this->resolveFor($this->createEntry($this->recipeType, 'Lasagne', ['mapHeadline' => str_repeat('Slow-cooked ragù ', 20)]));

        $this->assertLessThanOrEqual(EntryTypeMetaMapping::TITLE_MAX_CHARS, mb_strlen($meta->title));
        $this->assertStringEndsWith('…', $meta->title);
    }

    public function testSvgIsNeverTheSocialImageFromAnySource(): void
    {
        $svg = $this->createImageAsset('default.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>');
        $this->saveSettings(static fn(Settings $s) => $s->defaultSocialImageId = $svg->id);

        $meta = $this->resolveFor($this->createEntry($this->recipeType, 'Lasagne', ['mapSeo' => ['ogImageId' => $svg->id]]));

        $this->assertNull($meta->openGraph['image'] ?? null);
    }

    public function testMappedImageWithoutAPublicUrlFallsBackToTheDefaultImage(): void
    {
        $private = $this->createImageAsset('private.png', null, false);
        $default = $this->createImageAsset('default-social.png');
        $this->saveSettings(static function(Settings $s) use ($default): void {
            $s->entryTypeMetaDefaults = ['mapRecipes' => ['mapRecipe' => ['imageField' => 'mapHero']]];
            $s->defaultSocialImageId = $default->id;
        });

        $meta = $this->resolveFor($this->createEntry($this->recipeType, 'Lasagne', ['mapHero' => [$private->id]]));

        $this->assertStringContainsString('default-social', (string) ($meta->openGraph['image'] ?? ''));
    }

    public function testMappedImageIsEagerLoadedForTheWholeQueryResult(): void
    {
        $asset = $this->createImageAsset();
        $this->saveMapping(['mapRecipes' => ['mapRecipe' => ['imageField' => 'mapHero']]]);
        $first = $this->createEntry($this->recipeType, 'Lasagne', ['mapHero' => [$asset->id]]);
        $second = $this->createEntry($this->recipeType, 'Risotto', ['mapHero' => [$asset->id]]);

        $entries = Entry::find()->id([$first->id, $second->id])->orderBy('elements.id')->all();
        $this->assertCount(2, $entries);
        $this->assertNull($entries[1]->getEagerLoadedElements('beacon:entryTypeImage:mapHero'));

        $this->resolveFor($entries[0]);

        $loaded = $entries[1]->getEagerLoadedElements('beacon:entryTypeImage:mapHero');
        $this->assertNotNull($loaded, 'resolving the first entry must load the image for the second one too');
        $this->assertSame([$asset->id], $loaded->map(static fn(Asset $a): int => (int) $a->id)->all());
    }

    public function testDescriptionForFallsBackToTheMappedDescription(): void
    {
        $this->saveMapping(['mapRecipes' => ['mapRecipe' => ['descriptionField' => 'mapSummary']]]);

        $mapped = $this->createEntry($this->recipeType, 'Lasagne', ['mapSummary' => '<p>Layers of pasta.</p>']);
        $override = $this->createEntry($this->recipeType, 'Risotto', ['mapSummary' => 'Mapped.', 'mapSeo' => ['description' => 'Editor description.']]);
        $other = $this->createEntry($this->collectionType, 'Pasta dishes', ['mapSummary' => 'Not mapped.']);
        $map = Plugin::getInstance()->settings->get()->entryTypeMetaDefaults;

        $this->assertSame('Layers of pasta.', SeoFieldReader::descriptionFor($mapped, $map));
        $this->assertSame('Editor description.', SeoFieldReader::descriptionFor($override, $map));
        $this->assertNull(SeoFieldReader::descriptionFor($other, $map));
        $this->assertNull(SeoFieldReader::readDescriptionFor($mapped), 'the raw SEO field read stays unchanged');
    }

    /**
     * Issue #93: llms.txt is render-cached, so a mapping change must clear it.
     */
    public function testLlmsTxtShowsTheMappedDescriptionAfterTheMappingChanges(): void
    {
        $site = Craft::$app->getSites()->getPrimarySite();
        $siteSettings = Plugin::getInstance()->siteSettings;
        $original = $siteSettings->getLlms((int) $site->id);
        $siteSettings->saveLlms(new LlmsSettings(...[...get_object_vars($original), 'enabled' => true, 'sections' => ['mapRecipes']]));

        try {
            $this->createEntry($this->recipeType, 'Lasagne', ['mapSummary' => 'Layers of pasta.']);
            $before = (string) Plugin::getInstance()->publicFiles->llmsTxt($site);
            $this->assertStringContainsString('Lasagne', $before);
            $this->assertStringNotContainsString('Layers of pasta.', $before, 'no mapping yet');

            $this->saveMapping(['mapRecipes' => ['mapRecipe' => ['descriptionField' => 'mapSummary']]]);

            $this->assertStringContainsString('Layers of pasta.', (string) Plugin::getInstance()->publicFiles->llmsTxt($site));
        } finally {
            // The cross-request cache is not part of the test transaction.
            $siteSettings->saveLlms($original);
            Plugin::getInstance()->renderCache->flush((int) $site->id, RenderCacheType::LlmsTxt);
        }
    }

    public function testPreviewUsesTheUnsavedValuesOfTheMappedFieldsOnly(): void
    {
        $asset = $this->createImageAsset();
        $this->saveMapping(['mapRecipes' => ['mapRecipe' => ['titleField' => 'mapHeadline', 'imageField' => 'mapHero']]]);
        $entry = $this->createEntry($this->recipeType, 'Lasagne', ['mapHeadline' => 'Saved headline', 'mapSummary' => 'Saved summary.']);

        $controller = new SeoFieldController('seo-field', Plugin::getInstance());
        $apply = (new ReflectionObject($controller))->getMethod('applyUnsavedMappedFields');
        $apply->setAccessible(true);
        $apply->invoke($controller, $entry, [
            'mapHeadline' => 'Unsaved headline',
            'mapSummary' => 'Not mapped, so not applied.',
            'mapHero' => [(string) $asset->id, 'junk'],
        ]);

        $this->assertSame('Unsaved headline', $entry->getFieldValue('mapHeadline'));
        $this->assertSame('Saved summary.', $entry->getFieldValue('mapSummary'));
        $values = EntryTypeMetaMapping::readValues($entry, ['titleField' => 'mapHeadline', 'imageField' => 'mapHero']);
        $this->assertSame('Unsaved headline', $values['title']);
        $this->assertSame($asset->id, $values['image']?->id);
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

    private function createImageAsset(string $filename = 'map-hero.png', ?string $contents = null, bool $hasUrls = true): Asset
    {
        $dir = sys_get_temp_dir() . '/beacon-map-' . uniqid();
        mkdir($dir, 0777, true);
        $this->tempPaths[] = $dir;

        $fs = new Local(['name' => 'Map FS ' . uniqid(), 'handle' => 'mapFs' . uniqid(), 'hasUrls' => $hasUrls, 'url' => $hasUrls ? 'https://assets.example.test/' : null, 'path' => $dir]);
        $this->assertTrue(Craft::$app->getFs()->saveFilesystem($fs), 'save fs: ' . json_encode($fs->getErrors()));

        $volume = new Volume(['name' => 'Map Volume ' . uniqid(), 'handle' => 'mapVolume' . uniqid(), 'fsHandle' => $fs->handle]);
        $this->assertTrue(Craft::$app->getVolumes()->saveVolume($volume), 'save volume: ' . json_encode($volume->getErrors()));

        $tmp = $dir . '-upload-' . $filename;
        $this->tempPaths[] = $tmp;
        file_put_contents($tmp, $contents ?? base64_decode(self::PNG));

        $asset = new Asset();
        $asset->tempFilePath = $tmp;
        $asset->setFilename($filename);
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
        $this->clearSettingsCache();
    }

    /**
     * Drops both settings caches: the service's per-request copy and the
     * cross-request RecordCache entry, which the DB rollback does not reach.
     */
    private function clearSettingsCache(): void
    {
        SettingsRecord::invalidateCacheTag();
        $settingsService = Plugin::getInstance()->settings;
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
