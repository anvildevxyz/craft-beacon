<?php

namespace anvildev\beacon\helpers;

use craft\base\FieldInterface;
use craft\elements\Asset;
use craft\elements\db\AssetQuery;
use craft\elements\Entry;
use craft\fields\Assets as AssetsField;
use craft\fields\PlainText;
use craft\models\EntryType;
use Stringable;
use Throwable;

/**
 * The entry-type meta mapping tier (issue #61): per (section, entry type), an
 * admin picks which native field feeds the SEO title, description and social
 * image, plus a default Open Graph type and Twitter card.
 *
 * Holds the allowed values, the field-type rules for the CP pickers, row
 * normalization, and the readers that turn a mapped field into a meta value.
 * {@see \anvildev\beacon\services\MetaResolverService} applies the tier.
 *
 * @phpstan-type MappingRow array{
 *     titleField?: string,
 *     descriptionField?: string,
 *     imageField?: string,
 *     ogType?: string,
 *     twitterCard?: string,
 * }
 * @phpstan-type MappingMap array<string, array<string, MappingRow>>
 * @phpstan-type MappedValues array{
 *     title: ?string,
 *     description: ?string,
 *     image: ?Asset,
 *     ogType: ?string,
 *     twitterCard: ?string,
 * }
 *
 * @author anvildev
 */
final class EntryTypeMetaMapping
{
    /** Open Graph types the mapping may set as the default `og:type`. */
    public const OG_TYPES = ['website', 'article', 'profile', 'book'];

    /** Twitter card types the mapping may set as the default `twitter:card`. */
    public const TWITTER_CARDS = ['summary', 'summary_large_image'];

    /** Maximum length of a description read from a mapped field. */
    public const DESCRIPTION_MAX_CHARS = 160;

    /**
     * Maximum length of a title read from a mapped field. The picker also
     * offers CKEditor and multi-line fields, so a long text is cut.
     */
    public const TITLE_MAX_CHARS = 70;

    private const FIELD_KEYS = ['titleField', 'descriptionField', 'imageField'];

    /**
     * Upper limit for the raw field value that is converted to text. A long
     * CKEditor body is cut before its HTML is removed; the result is shortened
     * to DESCRIPTION_MAX_CHARS anyway.
     */
    private const RAW_TEXT_MAX_CHARS = 10000;

    private const ENUM_KEYS = ['ogType' => self::OG_TYPES, 'twitterCard' => self::TWITTER_CARDS];

    /**
     * An empty result: no mapping applies.
     *
     * @return MappedValues
     */
    public static function none(): array
    {
        return ['title' => null, 'description' => null, 'image' => null, 'ogType' => null, 'twitterCard' => null];
    }

    /**
     * Drops unknown keys, blank values and values outside the allowed sets.
     * Returns null when nothing is left, so empty rows are not stored.
     *
     * @param array<mixed> $row
     * @return MappingRow|null
     */
    public static function normalizeRow(array $row): ?array
    {
        $out = [];
        foreach (self::FIELD_KEYS as $key) {
            $value = is_string($row[$key] ?? null) ? trim($row[$key]) : '';
            if ($value !== '') {
                $out[$key] = $value;
            }
        }
        foreach (self::ENUM_KEYS as $key => $allowed) {
            $value = is_string($row[$key] ?? null) ? trim($row[$key]) : '';
            if (in_array($value, $allowed, true)) {
                $out[$key] = $value;
            }
        }

        return $out === [] ? null : $out;
    }

    /**
     * Normalizes a whole `sectionHandle => entryTypeHandle => row` map.
     * $rowFilter can remove keys from a row before it is normalized, or
     * return null to drop the row; it gets the section and entry type handles.
     *
     * @param array<mixed> $raw
     * @param (callable(string, string, array<mixed>): ?array<mixed>)|null $rowFilter
     * @return MappingMap
     */
    public static function normalizeMap(array $raw, ?callable $rowFilter = null): array
    {
        $out = [];
        foreach ($raw as $sectionHandle => $types) {
            if (!is_string($sectionHandle) || !is_array($types)) {
                continue;
            }
            foreach ($types as $typeHandle => $row) {
                if (!is_string($typeHandle) || !is_array($row)) {
                    continue;
                }
                if ($rowFilter !== null) {
                    $row = $rowFilter($sectionHandle, $typeHandle, $row);
                    if ($row === null) {
                        continue;
                    }
                }
                $normalized = self::normalizeRow($row);
                if ($normalized !== null) {
                    $out[$sectionHandle][$typeHandle] = $normalized;
                }
            }
        }
        return $out;
    }

    /**
     * The mapping row for an entry's (section, entry type) pair, or null when
     * there is none. $map is an already-normalized `entryTypeMetaDefaults`.
     *
     * @param array<mixed> $map
     * @return MappingRow|null
     */
    public static function rowFor(array $map, Entry $entry): ?array
    {
        $sectionHandle = $entry->getSection()?->handle;
        if ($sectionHandle === null) {
            return null;
        }
        $row = $map[$sectionHandle][$entry->getType()->handle] ?? null;
        /** @var MappingRow|null */
        return is_array($row) ? $row : null;
    }

    /**
     * The description read from the entry's mapped description field, or
     * null when there is no mapping or the field is empty.
     *
     * @param array<mixed> $map
     */
    public static function descriptionFor(array $map, Entry $entry): ?string
    {
        $row = self::rowFor($map, $entry);
        return $row !== null ? self::readValues($entry, $row, ['title', 'image'])['description'] : null;
    }

    /**
     * Reads the mapped values off an entry. A mapped field that is missing
     * from the entry's layout, has the wrong type, or is empty gives null, so
     * the resolver falls through to the next tier. Keys listed in $skip are
     * not read — the resolver passes the values the entry already overrides.
     *
     * @param MappingRow $row
     * @param list<'title'|'description'|'image'> $skip
     * @return MappedValues
     */
    public static function readValues(Entry $entry, array $row, array $skip = []): array
    {
        $values = self::none();
        $titleHandle = in_array('title', $skip, true) ? null : ($row['titleField'] ?? null);
        $descriptionHandle = in_array('description', $skip, true) ? null : ($row['descriptionField'] ?? null);
        $imageHandle = in_array('image', $skip, true) ? null : ($row['imageField'] ?? null);

        if ($titleHandle !== null) {
            $text = self::readText($entry, $titleHandle);
            $values['title'] = $text !== null
                ? Strings::truncateAtWord($text, self::TITLE_MAX_CHARS, '…', true)
                : null;
        }
        if ($descriptionHandle !== null) {
            $text = self::readText($entry, $descriptionHandle);
            $values['description'] = $text !== null
                ? Strings::truncateAtWord($text, self::DESCRIPTION_MAX_CHARS, '…', true)
                : null;
        }
        if ($imageHandle !== null) {
            $values['image'] = self::readImage($entry, $imageHandle);
        }
        $values['ogType'] = $row['ogType'] ?? null;
        $values['twitterCard'] = $row['twitterCard'] ?? null;

        return $values;
    }

    /**
     * Whether a field can feed the title or description: Plain Text, or a
     * CKEditor field (matched by class name, so CKEditor stays optional).
     */
    public static function isTextField(FieldInterface $field): bool
    {
        return $field instanceof PlainText || str_starts_with(get_class($field), 'craft\\ckeditor\\');
    }

    /** Whether a field can feed the social image: an Assets field. */
    public static function isImageField(FieldInterface $field): bool
    {
        return $field instanceof AssetsField;
    }

    /**
     * The fields of an entry type's layout that the CP pickers offer.
     *
     * @return array{text: list<array{handle: string, name: string}>, image: list<array{handle: string, name: string}>}
     */
    public static function pickerOptions(EntryType $entryType): array
    {
        $options = ['text' => [], 'image' => []];
        foreach ($entryType->getFieldLayout()->getCustomFields() as $field) {
            $option = ['handle' => (string) $field->handle, 'name' => (string) $field->name];
            if (self::isTextField($field)) {
                $options['text'][] = $option;
            } elseif (self::isImageField($field)) {
                $options['image'][] = $option;
            }
        }
        return $options;
    }

    /**
     * Converts a field value to one line of plain text: tags stripped,
     * entities decoded, whitespace collapsed. Null when nothing is left.
     */
    public static function toPlainText(mixed $value): ?string
    {
        if (!$value instanceof Stringable && !is_scalar($value)) {
            return null;
        }
        // Keep words apart when block tags are removed (`<p>a</p><p>b</p>`).
        $value = (string) preg_replace('/<(br|\/p|\/div|\/li|\/h[1-6])\b[^>]*>/i', ' $0', (string) $value);
        $text = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        return $text !== '' ? $text : null;
    }

    private static function readText(Entry $entry, string $handle): ?string
    {
        $field = $entry->getFieldLayout()?->getFieldByHandle($handle);
        if ($field === null || !self::isTextField($field)) {
            return null;
        }
        try {
            $value = $entry->getFieldValue($handle);
        } catch (Throwable) {
            return null;
        }
        if ($value instanceof Stringable || is_string($value)) {
            $value = mb_substr((string) $value, 0, self::RAW_TEXT_MAX_CHARS);
        }
        return self::toPlainText($value);
    }

    private static function readImage(Entry $entry, string $handle): ?Asset
    {
        $field = $entry->getFieldLayout()?->getFieldByHandle($handle);
        if ($field === null || !self::isImageField($field)) {
            return null;
        }
        try {
            $value = $entry->getFieldValue($handle);
        } catch (Throwable) {
            return null;
        }

        if ($value instanceof AssetQuery) {
            // eagerly() loads the relation for every entry of the same query
            // result in one query, so a list of entries is not N+1.
            $value = (clone $value)
                ->eagerly('beacon:entryTypeImage:' . $handle)
                ->kind(Asset::KIND_IMAGE)
                ->collect();
        }
        if (!is_iterable($value)) {
            return null;
        }
        foreach ($value as $asset) {
            if ($asset instanceof Asset && self::isSocialImage($asset)) {
                return $asset;
            }
        }
        return null;
    }

    /**
     * Whether an asset can be a social image. SVG is an image kind in Craft,
     * but Open Graph and Twitter cards do not support it.
     */
    public static function isSocialImage(Asset $asset): bool
    {
        return $asset->kind === Asset::KIND_IMAGE && strtolower((string) $asset->getExtension()) !== 'svg';
    }
}
