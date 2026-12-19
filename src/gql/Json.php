<?php

namespace livehand\seo\gql;

use craft\gql\GqlEntityRegistry;
use GraphQL\Error\Error;
use GraphQL\Language\AST\Node;
use GraphQL\Type\Definition\ScalarType;

/**
 * Any JSON value, returned as is: a page's structured data, ready for a
 * `<script type="application/ld+json">`. Output only.
 */
final class Json extends ScalarType
{
    public const NAME = 'LiveHandSeoJson';

    public static function getType(): self
    {
        return GqlEntityRegistry::getOrCreate(self::NAME, static fn(): self => new self([
            'name' => self::NAME,
            'description' => 'A JSON value (an object, list, string, number, boolean or null), returned as is.',
        ]));
    }

    public function serialize($value): mixed
    {
        return $value;
    }

    public function parseValue($value): never
    {
        throw new Error(self::NAME . ' is output only.');
    }

    public function parseLiteral(Node $valueNode, ?array $variables = null): never
    {
        throw new Error(self::NAME . ' is output only.');
    }
}
