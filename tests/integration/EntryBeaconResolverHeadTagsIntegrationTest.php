<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\fields\BeaconSeoField;
use anvildev\beacon\gql\resolvers\EntryBeaconResolver;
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
 * Covers the `headTags` field on the GraphQL `beacon` type: it must expose
 * the same tag-descriptor list `craft.beacon.headTags()` returns, resolved
 * for an arbitrary entry rather than the current request.
 * See https://github.com/anvildevxyz/craft-beacon/issues/63.
 *
 * @group requires-craft
 */
class EntryBeaconResolverHeadTagsIntegrationTest extends TestCase
{
    public function testHeadTagsFieldMatchesResolvedMeta(): void
    {
        if (!class_exists(\Craft::class) || Craft::$app === null) {
            $this->markTestSkipped('Requires initialized Craft app.');
        }

        $entry = $this->createLiveEntryWithSeo([
            'title' => 'GQL Head Tags Title',
            'description' => 'GQL head tags description',
        ]);

        $result = EntryBeaconResolver::resolve($entry);

        $this->assertArrayHasKey('headTags', $result);
        $tags = $result['headTags'];
        $this->assertNotEmpty($tags);
        foreach ($tags as $tag) {
            $this->assertArrayHasKey('tag', $tag);
            $this->assertArrayHasKey('attrs', $tag);
            $this->assertArrayHasKey('content', $tag);
        }

        $this->assertSame('title', $tags[0]['tag']);
        $this->assertSame($result['title'], $tags[0]['content']);

        $descriptionTag = null;
        foreach ($tags as $tag) {
            if ($tag['tag'] === 'meta' && ($tag['attrs']['name'] ?? null) === 'description') {
                $descriptionTag = $tag;
                break;
            }
        }
        $this->assertNotNull($descriptionTag, 'description meta tag is present');
        $this->assertSame($result['description'], $descriptionTag['attrs']['content']);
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
        $entryType->name = 'GQL Head Tags Page';
        $entryType->handle = 'gqlHeadTagsPage' . uniqid();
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
        $section->name = 'GQL Head Tags Pages';
        $section->handle = 'gqlHeadTagsPages' . uniqid();
        $section->type = Section::TYPE_CHANNEL;
        $section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => $site->id,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => 'gql-head-tags-pages/{slug}',
            ]),
        ]);
        $section->setEntryTypes([$entryType]);
        $this->assertTrue($entries->saveSection($section), 'save section: ' . json_encode($section->getErrors()));

        $entry = new Entry();
        $entry->sectionId = $section->id;
        $entry->typeId = $entryType->id;
        $entry->siteId = $site->id;
        $entry->title = (string) ($seoValue['title'] ?? 'GQL Head Tags Entry');
        $entry->slug = 'gql-head-tags-' . uniqid();
        $entry->enabled = true;
        $entry->postDate = new DateTime('-1 hour');
        $entry->setFieldValue('seo', $seoValue);
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), 'save entry: ' . json_encode($entry->getErrors()));

        return $entry;
    }
}
