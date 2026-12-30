<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Compilation;

use Rasuvaeff\OpenApiContract\Internal\Serialization\ParameterKind;
use Rasuvaeff\OpenApiContract\Internal\Validation\MediaType;
use Rasuvaeff\OpenApiContract\Internal\Validation\OpaqueBodyVerdict;
use Rasuvaeff\OpenApiContract\Internal\Validation\SchemaValueDecoder;
use Rasuvaeff\OpenApiContract\InvalidContract;
use Rasuvaeff\OpenApiContract\UnsupportedSerialization;

/**
 * The rules OAS 3.2 puts on an `in: querystring` parameter: the whole query
 * string is one value of one media type, declared by `content` alone. What
 * this package could not judge on any request is refused with the document.
 *
 * @internal
 */
final readonly class QueryStringParameter
{
    /** Fields that describe a `schema`-style parameter; "MUST NOT be used with `in: "querystring"`". */
    private const array FOREIGN_FIELDS = ['schema', 'style', 'explode', 'allowReserved'];

    /**
     * The parameter's `content`, which has exactly one entry.
     *
     * @param array<array-key, mixed> $parameter
     * @return non-empty-array<string, mixed>
     */
    public static function content(string $name, array $parameter): array
    {
        foreach (self::FOREIGN_FIELDS as $field) {
            if (array_key_exists($field, $parameter)) {
                throw new InvalidContract(sprintf('Querystring parameter "%s" must not declare %s: it is described by content', $name, $field));
            }
        }
        /** @var mixed $content */
        $content = $parameter['content'] ?? null;
        if (!is_array($content) || count($content) !== 1 || !is_string(array_key_first($content))) {
            throw new InvalidContract(sprintf('Querystring parameter "%s" must declare content with exactly one media type', $name));
        }

        /** @var non-empty-array<string, mixed> $content */
        return $content;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<array-key, mixed> $encoding
     */
    public static function assertSupported(string $name, string $mediaType, array $schema, array $encoding): void
    {
        $normalized = MediaType::normalize($mediaType);
        if (str_contains($normalized, '*') || str_starts_with($normalized, 'multipart/')) {
            throw new UnsupportedSerialization(sprintf('Querystring parameter "%s" uses unsupported media type "%s"', $name, $mediaType));
        }
        if ($schema === [] || MediaType::isJson($normalized)) {
            return;
        }
        if ($normalized !== 'application/x-www-form-urlencoded') {
            if (!OpaqueBodyVerdict::isStringSchema($schema)) {
                throw new UnsupportedSerialization(sprintf('Querystring parameter "%s" of media type "%s" requires a string schema', $name, $mediaType));
            }

            return;
        }
        if ((new SchemaValueDecoder())->kind($schema) !== ParameterKind::Object) {
            throw new UnsupportedSerialization(sprintf('Querystring parameter "%s" of media type "%s" requires an object schema', $name, $mediaType));
        }
        /** @var mixed $declaration */
        foreach ($encoding as $property => $declaration) {
            if (is_array($declaration) && !in_array($declaration['style'] ?? 'form', ['form', 'deepObject'], strict: true)) {
                throw new UnsupportedSerialization(sprintf('Querystring parameter "%s" uses an unsupported encoding style for "%s"', $name, (string) $property));
            }
        }
    }

    /**
     * A query string is either one value or a set of parameters, never both,
     * counting the Path Item's parameters and the operation's together.
     *
     * @param array<string, array{name: string, in: string, ...}> $parameters
     */
    public static function assertAlone(array $parameters, string $where): void
    {
        $locations = array_count_values(array_column($parameters, 'in'));
        $declared = $locations['querystring'] ?? 0;
        if ($declared > 1) {
            throw new InvalidContract(sprintf('OpenAPI %s declares more than one querystring parameter', $where));
        }
        if ($declared === 1 && isset($locations['query'])) {
            throw new InvalidContract(sprintf('OpenAPI %s declares a querystring parameter beside query parameters', $where));
        }
    }
}
