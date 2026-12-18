<?php

namespace anvildev\beacon\helpers;

/**
 * Field type checks that work on Craft 5 and Craft 6.
 *
 * Craft 6's core fields are new classes (`CraftCms\Cms\Field\PlainText` and so
 * on). They do not extend the legacy `craft\fields\*` classes that the Yii
 * adapter still ships, and they do not implement `craft\base\FieldInterface`.
 * An `instanceof craft\fields\PlainText` check is therefore false for every
 * real field on Craft 6. These checks accept both class names.
 *
 * @author Anvil Dev
 * @since 2.0.0
 */
final class FieldTypes
{
    private const CLASSES = [
        'assets' => ['craft\\fields\\Assets', 'CraftCms\\Cms\\Field\\Assets'],
        'date' => ['craft\\fields\\Date', 'CraftCms\\Cms\\Field\\Date'],
        'entries' => ['craft\\fields\\Entries', 'CraftCms\\Cms\\Field\\Entries'],
        'number' => ['craft\\fields\\Number', 'CraftCms\\Cms\\Field\\Number'],
        'plainText' => ['craft\\fields\\PlainText', 'CraftCms\\Cms\\Field\\PlainText'],
        'relation' => ['craft\\fields\\BaseRelationField', 'CraftCms\\Cms\\Field\\BaseRelationField'],
    ];

    public static function isAssets(object $field): bool
    {
        return self::is($field, 'assets');
    }

    public static function isDate(object $field): bool
    {
        return self::is($field, 'date');
    }

    public static function isEntries(object $field): bool
    {
        return self::is($field, 'entries');
    }

    public static function isNumber(object $field): bool
    {
        return self::is($field, 'number');
    }

    public static function isPlainText(object $field): bool
    {
        return self::is($field, 'plainText');
    }

    /** Any relation field: Entries, Assets, Categories, Users, Tags, … */
    public static function isRelation(object $field): bool
    {
        return self::is($field, 'relation');
    }

    private static function is(object $field, string $type): bool
    {
        foreach (self::CLASSES[$type] as $class) {
            if ($field instanceof $class) {
                return true;
            }
        }
        return false;
    }
}
