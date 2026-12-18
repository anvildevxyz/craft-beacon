<?php

namespace anvildev\beacon\services;

use anvildev\beacon\helpers\FieldTypes;
use Craft;
use craft\base\ElementInterface;
use craft\elements\Entry;
use yii\base\Component;

/**
 * Per-entry catalogue of value sources offered to the SEO field's schema
 * picker. Sources fall into three groups, each one rendered in its own
 * <optgroup> in the UI:
 *
 *  - native entry attributes (title, slug, postDate, dateUpdated, url)
 *  - custom fields from the entry layout (handle + label + a stable hint
 *    about the field type so the JS can colour the row)
 *  - SEO field paths (seo.title, seo.description, seo.canonical, seo.openGraph.image)
 *
 * Each row carries a `token` string ready to drop into the existing template
 * format (`{entry.title}`, `{seo.description}`) — that keeps the persistence
 * format and the {@see ExpressionEvaluator} hardening contract unchanged.
 *
 * @phpstan-type Source array{
 *     group: 'entry'|'field'|'seo',
 *     token: string,
 *     label: string,
 *     hint: string,
 * }
 */
class SchemaSourceCatalog extends Component
{
    /**
     * @return list<Source>
     */
    public function forEntry(?ElementInterface $entry): array
    {
        $sources = [
            ['group' => 'entry', 'token' => '{entry.title}', 'label' => Craft::t('beacon', 'schema.catalog.entry.title'), 'hint' => Craft::t('beacon', 'schema.catalog.string')],
            ['group' => 'entry', 'token' => '{entry.slug}', 'label' => Craft::t('beacon', 'shortLinks.edit.slug.label.4'), 'hint' => Craft::t('beacon', 'schema.catalog.string')],
            ['group' => 'entry', 'token' => '{entry.postDate}', 'label' => Craft::t('beacon', 'schema.catalog.post.date'), 'hint' => Craft::t('beacon', 'schema.catalog.datetime')],
            ['group' => 'entry', 'token' => '{entry.dateUpdated}', 'label' => Craft::t('beacon', 'schema.catalog.last.updated'), 'hint' => Craft::t('beacon', 'schema.catalog.datetime')],
            ['group' => 'entry', 'token' => '{entry.url}', 'label' => Craft::t('beacon', 'schema.catalog.public.url'), 'hint' => Craft::t('beacon', 'schema.catalog.url')],
            ['group' => 'seo', 'token' => '{seo.title}', 'label' => Craft::t('beacon', 'schema.catalog.seo.title'), 'hint' => Craft::t('beacon', 'schema.catalog.string')],
            ['group' => 'seo', 'token' => '{seo.description}', 'label' => Craft::t('beacon', 'schema.catalog.seo.description'), 'hint' => Craft::t('beacon', 'schema.catalog.string')],
            ['group' => 'seo', 'token' => '{seo.canonical}', 'label' => Craft::t('beacon', 'seoField.canonical.url.label'), 'hint' => Craft::t('beacon', 'schema.catalog.url')],
            ['group' => 'seo', 'token' => '{seo.openGraph.image}', 'label' => Craft::t('beacon', 'schema.catalog.social.image'), 'hint' => Craft::t('beacon', 'schema.catalog.url')],
        ];

        if ($entry instanceof Entry) {
            $sources = [...$sources, ...$this->customFieldSources($entry)];
        }

        return $sources;
    }

    /**
     * @return list<Source>
     */
    private function customFieldSources(Entry $entry): array
    {
        $layout = $entry->getFieldLayout();
        if ($layout === null) {
            return [];
        }

        $rows = [];
        foreach ($layout->getCustomFields() as $field) {
            $handle = (string) $field->handle;
            if ($handle === '') {
                continue;
            }
            $rows[] = [
                'group' => 'field',
                'token' => '{entry.' . $handle . '}',
                'label' => (string) $field->name . ' (' . $handle . ')',
                'hint' => $this->fieldHint($field),
            ];
        }

        return $rows;
    }

    private function fieldHint(object $field): string
    {
        return match (true) {
            FieldTypes::isAssets($field) => Craft::t('beacon', 'schema.catalog.asset'),
            FieldTypes::isDate($field) => Craft::t('beacon', 'schema.catalog.datetime'),
            FieldTypes::isNumber($field) => Craft::t('beacon', 'schema.catalog.number'),
            FieldTypes::isPlainText($field) => Craft::t('beacon', 'schema.catalog.string'),
            FieldTypes::isRelation($field) => Craft::t('beacon', 'schema.catalog.relation'),
            default => Craft::t('beacon', 'schema.catalog.mixed'),
        };
    }
}
