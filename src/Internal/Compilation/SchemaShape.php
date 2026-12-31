<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Compilation;

use Rasuvaeff\OpenApiContract\InvalidContract;

/**
 * Checks the Schema Objects of a document where it is compiled. One instance
 * serves the whole document: it remembers the definitions it has checked.
 *
 * @internal
 */
final readonly class SchemaShape
{
    /** The nesting `json_encode` admits by default. */
    private const int MAXIMUM_SCHEMA_DEPTH = 512;

    /** Keywords whose value is one subschema. @var list<string> */
    private const array SINGLE_SUBSCHEMA_KEYWORDS = [
        'additionalProperties', 'items', 'not', 'propertyNames', 'if', 'then', 'else',
        'contains', 'unevaluatedProperties', 'unevaluatedItems',
    ];

    /** Keywords whose value is a list of subschemas. @var list<string> */
    private const array SUBSCHEMA_LIST_KEYWORDS = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];

    /** Keywords whose value is a map of subschemas. @var list<string> */
    private const array SUBSCHEMA_MAP_KEYWORDS = ['$defs', 'properties', 'patternProperties', 'dependentSchemas'];

    public function __construct(
        private CheckedDefinitions $checkedDefinitions,
    ) {}

    /** @return array<string, mixed> */
    public function parameterSchema(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value)) {
            throw new InvalidContract('OpenAPI parameter schema must be an object');
        }
        // The empty schema decodes to the empty array, which is a list to
        // `array_is_list()` and the Schema Object with no keywords to us.
        if ($value !== [] && array_is_list($value)) {
            throw new InvalidContract('OpenAPI parameter schema must be an object');
        }
        $schema = $value;
        foreach (array_keys($schema) as $key) {
            if (!is_string($key)) {
                throw new InvalidContract('OpenAPI schema keys must be strings');
            }
        }
        $this->assertEncodable($schema, 'OpenAPI parameter schema');
        $this->assertSchemaShape($schema, 'parameter schema');

        /** @var array<string, mixed> $schema */
        return $schema;
    }

    /**
     * A Schema Object as the validators may read it: absent, one of the two
     * boolean schemas, or a keyword map. A list — the shape `schema: []`
     * decodes to — is none of those, and used to reach the value decoder at
     * request time, where it left as a bare `InvalidArgumentException` in one
     * direction and as "nothing declared" in the other.
     */
    public function assertSchema(mixed $schema, string $where): void
    {
        if ($schema === null || is_bool($schema)) {
            return;
        }
        $object = DeclaredShape::object($schema, sprintf('schema of %s', $where));
        if (is_array($object['$defs'] ?? null)) {
            $this->assertDefinitions($object['$defs'], $where);
            unset($object['$defs']);
        }
        // Encoding first bounds the depth of what follows: `json_encode`
        // refuses a structure deeper than 512 levels, so the recursive walk
        // below cannot be handed one that would exhaust the stack.
        $this->assertEncodable($object, sprintf('OpenAPI schema of %s', $where));
        $this->assertSchemaShape($object, $where);
    }

    /**
     * Every subschema the validators will read, checked where the document is
     * compiled rather than on the first message that happens to reach it.
     *
     * A nested `items` or `properties` member used to be read lazily, inside a
     * validator, where an unreadable one surfaced as "this message cannot be
     * deserialized" — the document's defect blamed on the traffic.
     *
     * @param array<array-key, mixed> $schema
     */
    private function assertSchemaShape(array $schema, string $where): void
    {
        foreach (array_keys($schema) as $key) {
            if (!is_string($key)) {
                throw new InvalidContract(sprintf('OpenAPI schema keys of %s must be strings', $where));
            }
        }
        foreach (self::SINGLE_SUBSCHEMA_KEYWORDS as $keyword) {
            if (array_key_exists($keyword, $schema)) {
                $this->assertSubschema($schema[$keyword], sprintf('%s of %s', $keyword, $where));
            }
        }
        foreach (self::SUBSCHEMA_LIST_KEYWORDS as $keyword) {
            if (!array_key_exists($keyword, $schema)) {
                continue;
            }
            $members = $schema[$keyword];
            if (!is_array($members) || !array_is_list($members)) {
                throw new InvalidContract(sprintf('OpenAPI %s of %s must be a list of schemas', $keyword, $where));
            }
            foreach (array_keys($members) as $index) {
                $this->assertSubschema($members[$index], sprintf('%s[%d] of %s', $keyword, $index, $where));
            }
        }
        foreach (self::SUBSCHEMA_MAP_KEYWORDS as $keyword) {
            if (!array_key_exists($keyword, $schema)) {
                continue;
            }
            // A member name is whatever the document wrote — PHP turns a
            // numeric-string key into an integer, and that is a legal name,
            // so only the member's own shape is checked here.
            /** @var mixed $member */
            foreach (DeclaredShape::object($schema[$keyword], sprintf('%s of %s', $keyword, $where)) as $name => $member) {
                $this->assertSubschema($member, sprintf('%s "%s" of %s', $keyword, (string) $name, $where));
            }
        }
    }

    private function assertSubschema(mixed $schema, string $where): void
    {
        if (is_bool($schema)) {
            return;
        }

        $this->assertSchemaShape(DeclaredShape::object($schema, $where), $where);
    }

    /**
     * The definitions of a schema, each checked the first time the document
     * shows it: a large document repeats a few hundred of them in thousands
     * of schemas.
     */
    private function assertDefinitions(mixed $definitions, string $where): void
    {
        /** @var mixed $definition */
        foreach (DeclaredShape::object($definitions, sprintf('$defs of %s', $where)) as $name => $definition) {
            if ($this->checkedDefinitions->has($name, $definition)) {
                continue;
            }
            // Two levels fewer than a schema may have: the map and its key.
            $this->assertEncodable($definition, sprintf('OpenAPI schema of %s', $where), depth: self::MAXIMUM_SCHEMA_DEPTH - 2);
            $this->assertSubschema($definition, sprintf('$defs "%s" of %s', (string) $name, $where));
            $this->checkedDefinitions->add($name, $definition);
        }
    }

    /**
     * A schema the validation backend can be handed at all. Everything on the
     * way to it — the compilation cache key, the directional rewrite, the
     * backend's own parse — goes through `json_encode`, which cannot express
     * `NAN`/`INF` (YAML spells both) or a malformed UTF-8 string. Discovering
     * that on the first request that happens to use the schema turned a
     * document defect into a raw `JsonException` out of a validate call.
     *
     * @param int<1, 512> $depth
     */
    private function assertEncodable(mixed $schema, string $where, int $depth = self::MAXIMUM_SCHEMA_DEPTH): void
    {
        try {
            json_encode($schema, JSON_THROW_ON_ERROR, $depth);
        } catch (\JsonException $exception) {
            throw new InvalidContract(sprintf('%s cannot be encoded for validation: %s', $where, $exception->getMessage()), $exception->getCode(), previous: $exception);
        }
    }
}
