<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Validation;

/**
 * What a schema says about a value that is not decoded yet, read through its
 * `$ref`, `allOf`, `anyOf` and `oneOf`.
 *
 * It answers which types to try and where a member's schema is, never whether
 * a value is valid: a branch that says nothing is left out rather than counted
 * as "anything goes", and the backend judges the decoded value whole.
 *
 * @internal
 */
final readonly class SchemaBranches
{
    /** @param array<array-key, mixed> $definitions the root schema's `$defs` */
    private function __construct(
        private array $definitions,
        private SchemaValueDecoder $values = new SchemaValueDecoder(),
    ) {}

    /** @param array<string, mixed> $root */
    public static function of(array $root): self
    {
        /** @var mixed $definitions */
        $definitions = $root['$defs'] ?? null;

        return new self(is_array($definitions) ? $definitions : []);
    }

    /**
     * The types the schema admits, or `null` when it names none.
     *
     * @param array<string, mixed> $schema
     * @param array<string, true> $visited the references followed to get here
     * @return list<string>|null
     */
    public function types(array $schema, array $visited = []): ?array
    {
        $types = $this->declaredTypes($schema);
        foreach ($this->conjuncts($schema, $visited) as [$conjunct, $path]) {
            $types = $this->both($types, $this->types($conjunct, $path));
        }
        foreach (['anyOf', 'oneOf'] as $keyword) {
            $union = null;
            foreach ($this->schemas($schema, $keyword) as $branch) {
                $admitted = $this->types($branch, $visited);
                if ($admitted !== null) {
                    $union = [...$union ?? [], ...$admitted];
                }
            }
            $types = $this->both($types, $union);
        }

        return $types;
    }

    /**
     * The schema of one member or list position, or `null` when nothing is
     * said about it. The schemas that apply together come back as one
     * `allOf`, alternatives as an `anyOf` inside it.
     *
     * @param array<string, mixed> $schema
     * @param array<string, true> $visited
     * @return array<string, mixed>|null
     */
    public function child(array $schema, int|string $key, bool $list, array $visited = []): ?array
    {
        $parts = $list ? $this->ownItem($schema, $key) : $this->ownMember($schema, (string) $key);
        foreach ($this->conjuncts($schema, $visited) as [$conjunct, $path]) {
            $part = $this->child($conjunct, $key, $list, $path);
            if ($part !== null) {
                $parts[] = $part;
            }
        }
        foreach (['anyOf', 'oneOf'] as $keyword) {
            $alternatives = [];
            foreach ($this->schemas($schema, $keyword) as $branch) {
                $types = $this->types($branch, $visited);
                if ($types !== null && !in_array($list ? 'array' : 'object', $types, strict: true)) {
                    continue;
                }
                $alternative = $this->child($branch, $key, $list, $visited);
                if ($alternative !== null) {
                    $alternatives[] = $alternative;
                }
            }
            if ($alternatives !== []) {
                $parts[] = ['anyOf' => $alternatives];
            }
        }

        return $parts === [] ? null : ['allOf' => $parts];
    }

    /**
     * @param array<string, mixed> $schema
     * @return list<array<string, mixed>>
     */
    private function ownItem(array $schema, int|string $key): array
    {
        /** @var mixed $tuple */
        $tuple = $schema['prefixItems'] ?? null;

        $item = $this->values->schema(is_array($tuple) && array_key_exists($key, $tuple) ? $tuple[$key] : $schema['items'] ?? null);

        return $item === null ? [] : [$item];
    }

    /**
     * @param array<string, mixed> $schema
     * @return list<array<string, mixed>>
     */
    private function ownMember(array $schema, string $name): array
    {
        $members = [];
        $properties = $this->values->properties($schema);
        if (isset($properties[$name])) {
            $members[] = $properties[$name];
        }
        /** @var mixed $patterns */
        $patterns = $schema['patternProperties'] ?? null;
        /** @var mixed $member */
        foreach (is_array($patterns) ? $patterns : [] as $pattern => $member) {
            if (preg_match("\x07" . $pattern . "\x07uD", $name) === 1) {
                $members[] = $this->values->schema($member) ?? [];
            }
        }
        if ($members !== []) {
            return $members;
        }
        $additional = $this->values->schema($schema['additionalProperties'] ?? null);

        return $additional === null ? [] : [$additional];
    }

    /**
     * The schemas that apply on top of this one: its `allOf` members and the
     * definition its `$ref` names. A definition already being read says
     * nothing new, and following it again would not end.
     *
     * @param array<string, mixed> $schema
     * @param array<string, true> $visited
     * @return list<array{array<string, mixed>, array<string, true>}>
     */
    private function conjuncts(array $schema, array $visited): array
    {
        $conjuncts = [];
        foreach ($this->schemas($schema, 'allOf') as $member) {
            $conjuncts[] = [$member, $visited];
        }
        /** @var mixed $reference */
        $reference = $schema['$ref'] ?? null;
        if (is_string($reference) && !isset($visited[$reference])) {
            $name = str_replace(['~1', '~0'], ['/', '~'], substr($reference, strlen('#/$defs/')));
            $definition = $this->values->schema($this->definitions[$name] ?? null);
            if ($definition !== null) {
                $conjuncts[] = [$definition, [...$visited, $reference => true]];
            }
        }

        return $conjuncts;
    }

    /**
     * @param array<string, mixed> $schema
     * @return list<array<string, mixed>>
     */
    private function schemas(array $schema, string $keyword): array
    {
        /** @var mixed $members */
        $members = $schema[$keyword] ?? null;

        $schemas = [];
        /** @var mixed $member */
        foreach (is_array($members) ? $members : [] as $member) {
            $member = $this->values->schema($member);
            if ($member !== null) {
                $schemas[] = $member;
            }
        }

        return $schemas;
    }

    /**
     * @param array<string, mixed> $schema
     * @return list<string>|null
     */
    private function declaredTypes(array $schema): ?array
    {
        /** @var mixed $type */
        $type = $schema['type'] ?? null;
        if ($type === null) {
            return null;
        }
        $types = [];
        /** @var mixed $name */
        foreach (is_array($type) ? $type : [$type] as $name) {
            if ($name === 'number') {
                // Every integer is a number, and an intersection has to know it.
                $types[] = 'integer';
            }
            if (is_string($name)) {
                $types[] = $name;
            }
        }

        return $types;
    }

    /**
     * @param list<string>|null $left
     * @param list<string>|null $right
     * @return list<string>|null
     */
    private function both(?array $left, ?array $right): ?array
    {
        if ($left === null || $right === null) {
            return $left ?? $right;
        }
        $both = [];
        foreach ($left as $type) {
            if (in_array($type, $right, strict: true)) {
                $both[] = $type;
            }
        }

        return $both;
    }
}
