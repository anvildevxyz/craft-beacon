<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\models\SitemapSettings;
use anvildev\beacon\Plugin;
use Craft;
use craft\elements\Entry;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;
use DateTime;

/**
 * search() must scope to the site's sitemap-included sections, the same
 * scope {@see \anvildev\beacon\services\WebMcpService::sections()} lists —
 * not just "live and not noindex".
 *
 * @group requires-craft
 */
class WebMcpSearchSectionScopeTest extends TestCase
{
    public function testSearchOnlyReturnsEntriesFromSitemapIncludedSections(): void
    {
        $site = Craft::$app->getSites()->getPrimarySite();
        $included = $this->createLiveEntry('included', 'Zephyrwidget included');
        $this->createLiveEntry('excludedsec', 'Zephyrwidget excluded');

        $this->saveSitemapSections($site->id, ['included']);

        // A leading `*` forces Craft's LIKE-based search path rather than
        // MySQL FULLTEXT, whose index update isn't visible to a MATCH AGAINST
        // query within the same uncommitted test transaction.
        $hits = Plugin::getInstance()->webMcp->search($site, '*Zephyrwidget');

        $urls = array_column($hits, 'url');
        $this->assertContains($included->getUrl(), $urls, 'the included-section entry must be found');
        $this->assertCount(1, $hits, 'the excluded-section entry must not be found');
    }

    public function testSearchReturnsNothingWhenNoSectionsAreIncludedInTheSitemap(): void
    {
        $site = Craft::$app->getSites()->getPrimarySite();
        $this->createLiveEntry('included', 'Zephyrwidget unconfigured');

        $this->saveSitemapSections($site->id, []);

        $this->assertSame([], Plugin::getInstance()->webMcp->search($site, 'Zephyrwidget'));
    }

    private function saveSitemapSections(int $siteId, array $sections): void
    {
        $current = Plugin::getInstance()->siteSettings->getSitemap($siteId);
        Plugin::getInstance()->siteSettings->saveSitemap(new SitemapSettings(
            siteId: $siteId,
            sections: $sections,
            excludeSections: $current->excludeSections,
            priority: $current->priority,
            changefreq: $current->changefreq,
            newsSections: $current->newsSections,
            sectionSitemap: $current->sectionSitemap,
            geoMarkdownFrontMatter: $current->geoMarkdownFrontMatter,
        ));
    }

    private function createLiveEntry(string $sectionHandle, string $title): Entry
    {
        $entries = Craft::$app->getEntries();
        $site = Craft::$app->getSites()->getPrimarySite();

        $section = $entries->getSectionByHandle($sectionHandle);
        if ($section === null) {
            $entryType = new EntryType();
            $entryType->name = $sectionHandle;
            $entryType->handle = $sectionHandle;
            $layout = new FieldLayout();
            $layout->type = Entry::class;
            $layout->setTabs([
                ['name' => 'Content', 'elements' => [['type' => EntryTitleField::class]]],
            ]);
            $entryType->setFieldLayout($layout);
            $this->assertTrue($entries->saveEntryType($entryType), 'save entry type: ' . json_encode($entryType->getErrors()));

            $section = new Section();
            $section->name = $sectionHandle;
            $section->handle = $sectionHandle;
            $section->type = Section::TYPE_CHANNEL;
            $section->setSiteSettings([
                new Section_SiteSettings([
                    'siteId' => $site->id,
                    'enabledByDefault' => true,
                    'hasUrls' => true,
                    'uriFormat' => $sectionHandle . '/{slug}',
                ]),
            ]);
            $section->setEntryTypes([$entryType]);
            $this->assertTrue($entries->saveSection($section), 'save section: ' . json_encode($section->getErrors()));
        }

        $entryType = $section->getEntryTypes()[0];
        $entry = new Entry();
        $entry->sectionId = $section->id;
        $entry->typeId = $entryType->id;
        $entry->siteId = $site->id;
        $entry->title = $title;
        $entry->slug = str_replace(' ', '-', strtolower($title));
        $entry->enabled = true;
        $entry->postDate = new DateTime('-1 hour');
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), 'save entry: ' . json_encode($entry->getErrors()));

        // Search indexing is normally queued; index synchronously so
        // Entry::find()->search() can see this entry within the test.
        Craft::$app->getSearch()->indexElementAttributes($entry);

        return $entry;
    }
}
