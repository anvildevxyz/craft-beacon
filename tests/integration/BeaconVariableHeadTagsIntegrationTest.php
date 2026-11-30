<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\fields\BeaconSeoField;
use anvildev\beacon\variables\BeaconVariable;
use Craft;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;
use DateTime;

/**
 * Covers `craft.beacon.headTags()` end to end: it must return the same
 * resolved meta `head()` renders, as a flat list of tag descriptors instead
 * of an HTML string. See https://github.com/anvildevxyz/craft-beacon/issues/63.
 *
 * @group requires-craft
 */
class BeaconVariableHeadTagsIntegrationTest extends TestCase
{
    public function testHeadTagsMatchesResolvedMeta(): void
    {
        if (!class_exists(\Craft::class) || Craft::$app === null) {
            $this->markTestSkipped('Requires initialized Craft app.');
        }

        $entry = $this->createLiveEntryWithSeo([
            'title' => 'Head Tags Integration Title',
            'description' => 'Head tags integration description',
            'canonical' => 'https://example.test/head-tags-canonical',
        ]);
        Craft::$app->getUrlManager()->setMatchedElement($entry);

        $variable = new BeaconVariable();
        $tags = $variable->headTags();

        $this->assertNotEmpty($tags);
        foreach ($tags as $tag) {
            $this->assertArrayHasKey('tag', $tag);
            $this->assertArrayHasKey('attrs', $tag);
            $this->assertArrayHasKey('content', $tag);
            $this->assertIsString($tag['tag']);
            $this->assertIsArray($tag['attrs']);
        }

        $this->assertSame('title', $tags[0]['tag']);
        $this->assertSame('Head Tags Integration Title', $tags[0]['content']);

        $descriptionTag = $this->findTagByAttr($tags, 'name', 'description');
        $this->assertNotNull($descriptionTag, 'description meta tag is present');
        $this->assertSame('Head tags integration description', $descriptionTag['attrs']['content']);

        $canonicalTag = $this->findLinkByRel($tags, 'canonical');
        $this->assertNotNull($canonicalTag, 'canonical link is present');
        $this->assertSame('https://example.test/head-tags-canonical', $canonicalTag['attrs']['href']);
    }

    public function testHeadTagsOmitsEmptySetTagOverride(): void
    {
        if (!class_exists(\Craft::class) || Craft::$app === null) {
            $this->markTestSkipped('Requires initialized Craft app.');
        }

        $entry = $this->createLiveEntryWithSeo([
            'title' => 'Head Tags Override Title',
            'description' => 'Some description',
        ]);
        Craft::$app->getUrlManager()->setMatchedElement($entry);

        $variable = new BeaconVariable();
        $variable->removeTag('description');
        $tags = $variable->headTags();

        $this->assertNull($this->findTagByAttr($tags, 'name', 'description'), 'removeTag() suppresses the tag in headTags() too');
    }

    /**
     * @param array<string,mixed> $seoValue
     */
    private function createLiveEntryWithSeo(array $seoValue): Entry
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
        $entryType->name = 'Head Tags Page';
        $entryType->handle = 'headTagsPage' . uniqid();
        $layout = new FieldLayout();
        $layout->type = Entry::class;
        $layout->setTabs([
            [
                'name' => 'Content',
                'elements' => [
                    ['type' => CustomField::class, 'fieldUid' => $field->uid],
                ],
            ],
        ]);
        $entryType->setFieldLayout($layout);
        $this->assertTrue($entries->saveEntryType($entryType), 'save entry type: ' . json_encode($entryType->getErrors()));

        $site = Craft::$app->getSites()->getPrimarySite();
        $section = new Section();
        $section->name = 'Head Tags Pages';
        $section->handle = 'headTagsPages' . uniqid();
        $section->type = Section::TYPE_CHANNEL;
        $section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => $site->id,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => 'head-tags-pages/{slug}',
            ]),
        ]);
        $section->setEntryTypes([$entryType]);
        $this->assertTrue($entries->saveSection($section), 'save section: ' . json_encode($section->getErrors()));

        $entry = new Entry();
        $entry->sectionId = $section->id;
        $entry->typeId = $entryType->id;
        $entry->siteId = $site->id;
        $entry->title = (string) ($seoValue['title'] ?? 'Head Tags Entry');
        $entry->slug = 'head-tags-' . uniqid();
        $entry->enabled = true;
        $entry->postDate = new DateTime('-1 hour');
        $entry->setFieldValue('seo', $seoValue);
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), 'save entry: ' . json_encode($entry->getErrors()));

        return $entry;
    }

    /**
     * @param list<array{tag:string,attrs:array<string,string>,content:?string}> $tags
     * @return array{tag:string,attrs:array<string,string>,content:?string}|null
     */
    private function findTagByAttr(array $tags, string $attr, string $name): ?array
    {
        foreach ($tags as $tag) {
            if ($tag['tag'] === 'meta' && ($tag['attrs'][$attr] ?? null) === $name) {
                return $tag;
            }
        }
        return null;
    }

    /**
     * @param list<array{tag:string,attrs:array<string,string>,content:?string}> $tags
     * @return array{tag:string,attrs:array<string,string>,content:?string}|null
     */
    private function findLinkByRel(array $tags, string $rel): ?array
    {
        foreach ($tags as $tag) {
            if ($tag['tag'] === 'link' && ($tag['attrs']['rel'] ?? null) === $rel) {
                return $tag;
            }
        }
        return null;
    }
}
