<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Validation;

use Rasuvaeff\OpenApiContract\Internal\Serialization\ParameterKind;

/**
 * Types the text of a parameter, a form property, a part or a header. A
 * schema that declares its own `type` is read by it alone; one that leaves
 * it to `$ref`, `allOf`, `anyOf` or `oneOf` is read by {@see SchemaBranches}.
 *
 * Where the alternatives admit both a single value and a list, one pair and
 * several look alike to neither, so such a value is read as a single one, as
 * is a composed object.
 *
 * @internal
 */
final readonly class WireTypes
{
    private function __construct(
        private SchemaBranches $branches,
        private SchemaValueDecoder $values = new SchemaValueDecoder(),
    ) {}

    /** @param array<string, mixed> $root the schema whose `$defs` the references name */
    public static function of(array $root): self
    {
        return new self(SchemaBranches::of($root));
    }

    /** @param array<string, mixed> $schema */
    public function kind(array $schema): ParameterKind
    {
        if (array_key_exists('type', $schema)) {
            return $this->values->kind($schema);
        }
        $types = array_diff($this->branches->types($schema) ?? [], ['null']);

        return $types !== [] && array_diff($types, ['array']) === [] ? ParameterKind::List : ParameterKind::Scalar;
    }

    /** @param array<string, mixed> $schema */
    public function scalar(string $value, array $schema): string|int|float|bool|null
    {
        if (array_key_exists('type', $schema)) {
            return $this->values->scalar($value, $schema);
        }
        $types = $this->branches->types($schema);

        return $this->values->scalar($value, $types === null ? [] : ['type' => $types]);
    }

    /**
     * @param string|list<string>|array<string, mixed> $value
     * @param array<string, mixed> $schema
     */
    public function coerce(string|array $value, array $schema): string|int|float|bool|array|object|null
    {
        if (is_string($value)) {
            return $this->scalar($value, $schema);
        }
        $list = array_is_list($value);
        $result = [];
        /** @var mixed $item */
        foreach ($value as $key => $item) {
            if (is_string($item)) {
                $result[$key] = $this->scalar($item, $this->child($schema, $key, $list));
            }
        }

        return $list ? $result : (object) $result;
    }

    /**
     * The schema of a member or a list position; empty when none is declared.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function child(array $schema, int|string $key, bool $list): array
    {
        $child = $this->branches->child($schema, $key, $list) ?? [];
        /** @var mixed $parts */
        $parts = $child['allOf'] ?? null;

        // One declaration is that declaration: its own `type` reads the value.
        return is_array($parts) && count($parts) === 1 ? ($this->values->schema($parts[0] ?? null) ?? []) : $child;
    }
}
