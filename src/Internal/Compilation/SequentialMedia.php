<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Compilation;

use Rasuvaeff\OpenApiContract\Internal\Serialization\ParameterKind;
use Rasuvaeff\OpenApiContract\Internal\Validation\MediaType;
use Rasuvaeff\OpenApiContract\Internal\Validation\OpaqueBodyVerdict;
use Rasuvaeff\OpenApiContract\Internal\Validation\SchemaValueDecoder;
use Rasuvaeff\OpenApiContract\Internal\Validation\SequentialBodyDecoder;
use Rasuvaeff\OpenApiContract\InvalidContract;
use Rasuvaeff\OpenApiContract\UnsupportedSerialization;

/**
 * Content OAS 3.2 reads item by item: which Media Type Objects describe it,
 * and which of its fields cannot be evaluated. Those are refused with the
 * document, because a field that is read past leaves a body nobody checked
 * looking like a valid one.
 *
 * @internal
 */
final readonly class SequentialMedia
{
    private const array POSITIONAL_FIELDS = ['prefixEncoding', 'itemEncoding'];

    /** @param array<array-key, mixed> $media */
    public static function assertSupported(array $media, string $mediaType, string $where): void
    {
        $positional = self::isPositional($mediaType);
        if (!$positional && !SequentialBodyDecoder::reads($mediaType)) {
            // A media type range may match a type that is no sequence.
            self::refuseFields($media, ['itemSchema'], $where);
        }
        // The specification ignores the encoding fields under a media type
        // they do not apply to; a range may cover one they do.
        $normalized = MediaType::normalize($mediaType);
        $multipart = $normalized === '*/*' || str_starts_with($normalized, 'multipart/');
        if ($multipart) {
            // Parts are read by name or by position, never both ways, so the
            // encodings of the other reading would go unchecked.
            self::refuseFields($media, self::isList($media, $mediaType) ? ['encoding'] : self::POSITIONAL_FIELDS, $where);
        }
        if (!$multipart && $normalized !== 'application/x-www-form-urlencoded') {
            return;
        }
        /** @var mixed $encoding */
        $encoding = $media['encoding'] ?? null;
        /** @var mixed $declaration */
        foreach (is_array($encoding) ? $encoding : [] as $property => $declaration) {
            self::refuseNested($declaration, sprintf('encoding "%s" of %s', (string) $property, $where));
        }
        /** @var mixed $declaration */
        foreach ($positional ? self::positionalEncodings($media, $where) : [] as $position => $declaration) {
            self::refuseNested($declaration, sprintf('%s of %s', $position, $where));
        }
    }

    /**
     * The Encoding Objects a multipart body declares by position, under the
     * field each is declared in. Empty for media types they do not apply to.
     *
     * @param array<array-key, mixed> $media
     * @return array<string, mixed>
     */
    public static function positionalEncodings(array $media, string $where): array
    {
        $declarations = [];
        /** @var mixed $prefix */
        $prefix = $media['prefixEncoding'] ?? [];
        if (!is_array($prefix) || !array_is_list($prefix)) {
            throw new InvalidContract(sprintf('OpenAPI prefixEncoding of %s must be a list', $where));
        }
        /** @var mixed $declaration */
        foreach ($prefix as $index => $declaration) {
            /** @psalm-var mixed */
            $declarations[sprintf('prefixEncoding %d', $index)] = $declaration;
        }
        if (array_key_exists('itemEncoding', $media)) {
            /** @psalm-var mixed */
            $declarations['itemEncoding'] = $media['itemEncoding'];
        }

        return $declarations;
    }

    /** Whether parts of the media type are items by position, not fields by name. */
    public static function isPositional(string $mediaType): bool
    {
        $normalized = MediaType::normalize($mediaType);

        return str_starts_with($normalized, 'multipart/') && !in_array($normalized, ['multipart/*', 'multipart/form-data'], strict: true);
    }

    /**
     * Whether a body of the media type is judged as a list. A string schema
     * without `itemSchema` keeps describing the raw text, and an object schema
     * the parts of a multipart body by name.
     *
     * @param array<array-key, mixed> $media
     */
    public static function isList(array $media, string $mediaType): bool
    {
        $positional = self::isPositional($mediaType);
        if (!$positional && !SequentialBodyDecoder::reads($mediaType)) {
            return false;
        }
        if (isset($media['itemSchema'])) {
            return true;
        }
        /** @var mixed $schema */
        $schema = $media['schema'] ?? null;
        if (!is_array($schema) || $schema === []) {
            return $positional && (isset($media['prefixEncoding']) || isset($media['itemEncoding']));
        }
        /** @var array<string, mixed> $schema */
        if (OpaqueBodyVerdict::isStringSchema($schema)) {
            return false;
        }

        // Without a type or a member keyword an array would satisfy an object's
        // schema vacuously, so such a multipart body stays refused.
        return !$positional
            || (new SchemaValueDecoder())->kind($schema) === ParameterKind::List
            || (!isset($schema['type']) && (isset($schema['items']) || isset($schema['prefixItems'])));
    }

    /**
     * `itemSchema` as the schema of the whole list, so that a failure names
     * the item it is in; `null` when it constrains nothing. What the schema
     * keeps at its root for references to reach stays at the root.
     *
     * @return array<string, mixed>|null
     */
    public static function listSchema(mixed $itemSchema): ?array
    {
        if (in_array($itemSchema, [null, true, []], strict: true)) {
            return null;
        }
        $list = ['type' => 'array'];
        foreach (['$schema', '$defs'] as $keyword) {
            if (is_array($itemSchema) && array_key_exists($keyword, $itemSchema)) {
                /** @psalm-var mixed */
                $list[$keyword] = $itemSchema[$keyword];
                unset($itemSchema[$keyword]);
            }
        }

        return $list + ['items' => $itemSchema];
    }

    private static function refuseNested(mixed $declaration, string $where): void
    {
        if (is_array($declaration)) {
            self::refuseFields($declaration, ['encoding', ...self::POSITIONAL_FIELDS], $where);
        }
    }

    /**
     * @param array<array-key, mixed> $node
     * @param list<string> $fields
     */
    private static function refuseFields(array $node, array $fields, string $where): void
    {
        foreach ($fields as $field) {
            if (array_key_exists($field, $node)) {
                throw new UnsupportedSerialization(sprintf('OpenAPI %s of %s is not supported', $field, $where));
            }
        }
    }
}
