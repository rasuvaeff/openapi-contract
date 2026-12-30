<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Validation;

use Rasuvaeff\OpenApiContract\Internal\Serialization\DuplicateParameterValue;

/**
 * Reads the `name[a][b]=value` pairs of a `deepObject` value.
 *
 * OpenAPI defines the style for an object of scalars and leaves everything
 * else undefined, while documents use it for lists, nested objects and
 * unions. What is undefined there is read the way PHP reads it: every bracket
 * is a level, `[]` takes the next index, and the bare name is the value
 * itself. The two places PHP answers by dropping a value — a name given twice,
 * and a name that is both a value and a container — are refused instead.
 *
 * @internal
 */
final readonly class DeepObjectDecoder
{
    /** The depth a JSON body is read to, and PHP's own `max_input_nesting_level`. */
    private const int MAX_DEPTH = 64;

    public function __construct(
        private SchemaValueDecoder $values = new SchemaValueDecoder(),
    ) {}

    /** Whether a decoded pair name belongs to the value called `$name`. */
    public static function claims(string $name, string $key): bool
    {
        return $key === $name || str_starts_with($key, $name . '[');
    }

    /**
     * @param string $wire the percent-encoded pairs {@see claims()} accepts, joined by `&`
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $root the Schema Object that carries the `$defs` of `$schema`
     */
    public function decode(string $name, string $wire, array $schema, array $root): string|int|float|bool|array|object|null
    {
        $pairs = [];
        foreach (explode('&', $wire) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $pairs[] = [$this->path($name, rawurldecode($key)), rawurldecode($value)];
        }

        return $this->value($this->tree($name, $pairs, depth: 0), $schema, SchemaBranches::of($root));
    }

    /** @return list<string> */
    private function path(string $name, string $key): array
    {
        $brackets = substr($key, strlen($name));
        if ($brackets === '') {
            return [];
        }
        if (preg_match('/^(?:\[[^\[\]]*\])+\z/', $brackets) !== 1) {
            throw new \InvalidArgumentException(sprintf('Parameter "%s" has malformed brackets', $name));
        }
        $path = explode('][', substr($brackets, 1, -1));
        if (count($path) > self::MAX_DEPTH) {
            throw new \InvalidArgumentException(sprintf('Parameter "%s" is nested deeper than %d levels', $name, self::MAX_DEPTH));
        }

        return $path;
    }

    /**
     * Grouped level by level rather than inserted pair by pair: the pairs are
     * the client's, and copying a node per pair is quadratic in their number.
     *
     * @param non-empty-list<array{list<string>, string}> $pairs
     * @return string|array<array-key, mixed>
     */
    private function tree(string $name, array $pairs, int $depth): string|array
    {
        /** @var array<array-key, non-empty-list<array{list<string>, string}>> $groups */
        $groups = [];
        $leaf = null;
        foreach ($pairs as $pair) {
            $segment = $pair[0][$depth] ?? null;
            if ($segment === null) {
                if ($leaf !== null) {
                    throw new DuplicateParameterValue(sprintf('Parameter "%s" occurs more than once', $name));
                }
                $leaf = $pair[1];
            } elseif ($segment === '') {
                $groups[] = [$pair];
            } else {
                $groups[$segment][] = $pair;
            }
        }
        if ($leaf !== null) {
            if ($groups !== []) {
                throw new \InvalidArgumentException(sprintf('Parameter "%s" is both a value and a container', $name));
            }

            return $leaf;
        }

        return array_map(fn(array $group): string|array => $this->tree($name, $group, $depth + 1), $groups);
    }

    /**
     * @param string|array<array-key, mixed> $node
     * @param array<string, mixed> $schema
     */
    private function value(string|array $node, array $schema, SchemaBranches $branches): string|int|float|bool|array|object|null
    {
        $types = $branches->types($schema);
        if (is_string($node)) {
            return $this->values->scalar($node, $types === null ? [] : ['type' => $types]);
        }
        // Indices name positions, so `[1]=b&[0]=a` is the list `[a, b]`.
        $ordered = $node;
        ksort($ordered);
        $list = array_is_list($ordered) && ($types === null || in_array('array', $types, strict: true) || !in_array('object', $types, strict: true));
        $result = [];
        /** @var string|array<array-key, mixed> $child */
        foreach ($list ? $ordered : $node as $key => $child) {
            $result[$key] = $this->value($child, $branches->child($schema, $key, $list) ?? [], $branches);
        }

        return $list ? $result : (object) $result;
    }
}
