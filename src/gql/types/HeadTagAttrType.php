<?php

namespace anvildev\beacon\gql\types;

use GraphQL\Type\Definition\Type;

/** @phpstan-import-type GqlFieldDefinitionMap from \anvildev\beacon\gql\types\BeaconObjectType */
class HeadTagAttrType extends BeaconObjectType
{
    public static function getName(): string
    {
        return 'BeaconHeadTagAttr';
    }

    protected static function getDescription(): string
    {
        return 'A single HTML attribute on a Beacon head-tag descriptor.';
    }

    /** @return GqlFieldDefinitionMap */
    public static function getFieldDefinitions(): array
    {
        return [
            'name' => ['type' => Type::nonNull(Type::string())],
            'value' => ['type' => Type::nonNull(Type::string())],
        ];
    }
}
