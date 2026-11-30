<?php

namespace anvildev\beacon\gql\types;

use GraphQL\Type\Definition\Type;

/**
 * @phpstan-import-type GqlFieldDefinitionMap from \anvildev\beacon\gql\types\BeaconObjectType
 * @phpstan-import-type HeadTag from \anvildev\beacon\types\ArrayShapes
 */
class HeadTagType extends BeaconObjectType
{
    public static function getName(): string
    {
        return 'BeaconHeadTag';
    }

    protected static function getDescription(): string
    {
        return 'A single <head> tag descriptor (title/link/meta/script) for client-side head management.';
    }

    /** @return GqlFieldDefinitionMap */
    public static function getFieldDefinitions(): array
    {
        return [
            'tag' => [
                'type' => Type::nonNull(Type::string()),
                'description' => 'The HTML element name: `title`, `link`, `meta`, or `script`.',
            ],
            'attrs' => [
                'type' => Type::nonNull(Type::listOf(Type::nonNull(HeadTagAttrType::getType()))),
                'description' => 'The element\'s attributes as name/value pairs, e.g. `{name: "description", value: "..."}`.',
                'resolve' => static fn(array $source): array => self::attrsToPairs($source['attrs'] ?? []),
            ],
            'content' => [
                'type' => Type::string(),
                'description' => 'Text content for `title` and `script` tags; null for self-closing `link`/`meta` tags.',
            ],
        ];
    }

    /**
     * @param array<string,string> $attrs
     * @return list<array{name:string,value:string}>
     */
    private static function attrsToPairs(array $attrs): array
    {
        $pairs = [];
        foreach ($attrs as $name => $value) {
            $pairs[] = ['name' => $name, 'value' => $value];
        }
        return $pairs;
    }
}
