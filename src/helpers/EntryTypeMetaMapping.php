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
 * @phpstan-type MappedValues array{
 *     title: ?string,
 *     description: ?string,
 *     imageAssetId: ?int,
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

    private const FIELD_KEYS = ['titleField', 'descriptionField', 'imageField'];

    /**
     * An empty result: no mapping applies.
     *
     * @return MappedValues
     */
    public static function none(): array
    {
        return ['title' => null, 'description' => null, 'imageAssetId' => null, 'ogType' => null, 'twitterCard' => null];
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
        $ogType = is_string($row['ogType'] ?? null) ? trim($row['ogType']) : '';
        if (in_array($ogType, self::OG_TYPES, true)) {
            $out['ogType'] = $ogType;
        }
        $twitterCard = is_string($row['twitterCard'] ?? null) ? trim($row['twitterCard']) : '';
        if (in_array($twitterCard, self::TWITTER_CARDS, true)) {
            $out['twitterCard'] = $twitterCard;
        }

        return $out === [] ? null : $out;
    }

    /**
     * The mapping row for a (section, entry type) pair, or an empty array.
     *
     * @param mixed $map The stored `entryTypeMetaDefaults` setting.
     * @return MappingRow
     */
    public static function rowFor(mixed $map, ?string $sectionHandle, ?string $entryTypeHandle): array
    {
        if (!is_array($map) || $sectionHandle === null || $sectionHandle === '' || $entryTypeHandle === null || $entryTypeHandle === '') {
            return [];
        }
        $row = $map[$sectionHandle][$entryTypeHandle] ?? null;
        if (!is_array($row)) {
            return [];
        }
        return self::normalizeRow($row) ?? [];
    }

    /**
     * Reads the mapped values off an entry. A mapped field that is missing
     * from the entry's layout, has the wrong type, or is empty gives null, so
     * the resolver falls through to the next tier.
     *
     * @param MappingRow $row
     * @return MappedValues
     */
    public static function readValues(Entry $entry, array $row): array
    {
        $values = self::none();
        if ($row === []) {
            return $values;
        }

        if (isset($row['titleField'])) {
            $values['title'] = self::readText($entry, $row['titleField']);
        }
        if (isset($row['descriptionField'])) {
            $text = self::readText($entry, $row['descriptionField']);
            $values['description'] = $text !== null ? self::truncate($text, self::DESCRIPTION_MAX_CHARS) : null;
        }
        if (isset($row['imageField'])) {
            $values['imageAssetId'] = self::readImageAssetId($entry, $row['imageField']);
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
        if ($value instanceof Stringable || is_scalar($value)) {
            $value = (string) $value;
        } else {
            return null;
        }
        // Keep words apart when block tags are removed (`<p>a</p><p>b</p>`).
        $value = (string) preg_replace('/<(br|\/p|\/div|\/li|\/h[1-6])\b[^>]*>/i', ' $0', $value);
        $text = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        return $text !== '' ? $text : null;
    }

    /**
     * Shortens text to at most $max characters at a word boundary, with an
     * ellipsis. Text that already fits is returned unchanged.
     */
    public static function truncate(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $lastSpace = mb_strrpos($cut, ' ');
        if ($lastSpace !== false && $lastSpace > (int) ($max * 0.6)) {
            $cut = mb_substr($cut, 0, $lastSpace);
        }
        return rtrim($cut, " \t\n\r\0\x0B,;:.-") . '…';
    }

    private static function readText(Entry $entry, string $handle): ?string
    {
        $field = self::layoutField($entry, $handle);
        if ($field === null || !self::isTextField($field)) {
            return null;
        }
        try {
            return self::toPlainText($entry->getFieldValue($handle));
        } catch (Throwable) {
            return null;
        }
    }

    private static function readImageAssetId(Entry $entry, string $handle): ?int
    {
        $field = self::layoutField($entry, $handle);
        if ($field === null || !self::isImageField($field)) {
            return null;
        }
        try {
            $value = $entry->getFieldValue($handle);
        } catch (Throwable) {
            return null;
        }

        if ($value instanceof AssetQuery) {
            $asset = (clone $value)->kind(Asset::KIND_IMAGE)->one();
            return $asset instanceof Asset ? (int) $asset->id : null;
        }
        if (is_iterable($value)) {
            // Eager-loaded relation: an ElementCollection of assets.
            foreach ($value as $asset) {
                if ($asset instanceof Asset && $asset->kind === Asset::KIND_IMAGE) {
                    return (int) $asset->id;
                }
            }
        }
        return null;
    }

    private static function layoutField(Entry $entry, string $handle): ?FieldInterface
    {
        try {
            return $entry->getFieldLayout()?->getFieldByHandle($handle);
        } catch (Throwable) {
            return null;
        }
    }
}
