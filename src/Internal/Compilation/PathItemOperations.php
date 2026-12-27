<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Compilation;

use Rasuvaeff\OpenApiContract\InvalidContract;
use Rasuvaeff\OpenApiContract\SchemaDialect;

/**
 * The operations a Path Item declares, and where each is written: under a
 * field of its own (`get`), or — from OAS 3.2 — in the `additionalOperations`
 * map, keyed by the method exactly as the request sends it.
 *
 * @internal
 */
final readonly class PathItemOperations
{
    private const string ADDITIONAL = 'additionalOperations';

    /** @var list<string> */
    private const array FIELDS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    /** The method OAS 3.2 gave a field of its own; an unknown field before it. */
    private const string QUERY = 'query';

    /** An HTTP method is a token (RFC 9110, section 5.6.2). */
    private const string TOKEN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+\z/';

    /**
     * @param array<array-key, mixed> $pathItem
     * @return list<array{method: string, field: list<string>, raw: mixed}> `field` is the way from the Path Item to
     *         the operation
     */
    public static function of(array $pathItem, SchemaDialect $dialect, string $where): array
    {
        $operations = [];
        foreach (self::fields($dialect) as $field) {
            if (array_key_exists($field, $pathItem)) {
                $operations[] = ['method' => strtoupper($field), 'field' => [$field], 'raw' => $pathItem[$field]];
            }
        }
        if ($dialect !== SchemaDialect::OpenApi32 || !array_key_exists(self::ADDITIONAL, $pathItem)) {
            return $operations;
        }
        /** @var mixed $additional */
        $additional = $pathItem[self::ADDITIONAL];
        if (!is_array($additional) || ($additional !== [] && array_is_list($additional))) {
            throw new InvalidContract(sprintf('OpenAPI additionalOperations of %s must be an object', $where));
        }
        /**
         * @var array-key $key
         * @var mixed $raw
         */
        foreach ($additional as $key => $raw) {
            $method = (string) $key;
            if (preg_match(self::TOKEN, $method) !== 1) {
                throw new InvalidContract(sprintf('OpenAPI additionalOperations of %s declares an invalid HTTP method "%s"', $where, $method));
            }
            if (self::hasField($method)) {
                throw new InvalidContract(sprintf(
                    'OpenAPI additionalOperations of %s must not declare "%s": the method has the field "%s"',
                    $where,
                    $method,
                    strtolower($method),
                ));
            }
            $operations[] = ['method' => $method, 'field' => [self::ADDITIONAL, $method], 'raw' => $raw];
        }

        return $operations;
    }

    /**
     * The Path Item without the operations the predicate turns down, and
     * whether any was kept.
     *
     * @param array<array-key, mixed> $pathItem
     * @param callable(string, mixed): bool $keep
     * @return array{0: array<array-key, mixed>, 1: bool}
     */
    public static function filter(array $pathItem, SchemaDialect $dialect, callable $keep): array
    {
        $kept = false;
        foreach (self::fields($dialect) as $field) {
            if (!array_key_exists($field, $pathItem)) {
                continue;
            }
            if ($keep(strtoupper($field), $pathItem[$field])) {
                $kept = true;
            } else {
                unset($pathItem[$field]);
            }
        }
        /** @var mixed $additional */
        $additional = $pathItem[self::ADDITIONAL] ?? null;
        if ($dialect === SchemaDialect::OpenApi32 && is_array($additional)) {
            $selected = array_filter(
                $additional,
                static fn(mixed $raw, int|string $method): bool => $keep((string) $method, $raw),
                ARRAY_FILTER_USE_BOTH,
            );
            $kept = $kept || $selected !== [];
            $pathItem[self::ADDITIONAL] = $selected;
        }

        return [$pathItem, $kept];
    }

    /**
     * The method of a request as operations are keyed by it. A method with a
     * field of its own is matched in any case, as it always was; any other is
     * case-sensitive, as HTTP has it and as `additionalOperations` spells it.
     */
    public static function canonicalMethod(string $method): string
    {
        return self::hasField($method) ? strtoupper($method) : $method;
    }

    /**
     * The way from the Path Item to the operation of a method.
     *
     * @return list<string>
     */
    public static function fieldOf(string $method): array
    {
        return self::hasField($method) ? [strtolower($method)] : [self::ADDITIONAL, $method];
    }

    private static function hasField(string $method): bool
    {
        return in_array(strtolower($method), [...self::FIELDS, self::QUERY], strict: true);
    }

    /** @return list<string> */
    private static function fields(SchemaDialect $dialect): array
    {
        return $dialect === SchemaDialect::OpenApi32 ? [...self::FIELDS, self::QUERY] : self::FIELDS;
    }
}
