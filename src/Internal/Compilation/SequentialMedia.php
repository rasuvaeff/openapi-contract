<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Compilation;

use Rasuvaeff\OpenApiContract\Internal\Validation\MediaType;
use Rasuvaeff\OpenApiContract\UnsupportedSerialization;

/**
 * Refuses the Media Type Object fields OAS 3.2 added for content read item
 * by item. None of them is evaluated yet, and a field that is read past
 * leaves a body nobody checked looking like a valid one.
 *
 * @internal
 */
final readonly class SequentialMedia
{
    private const array POSITIONAL_FIELDS = ['prefixEncoding', 'itemEncoding'];

    /** @param array<array-key, mixed> $media */
    public static function refuse(array $media, string $mediaType, string $where): void
    {
        self::refuseFields($media, ['itemSchema'], $where);
        // The specification ignores the encoding fields under a media type
        // they do not apply to; a range may cover one they do.
        $normalized = MediaType::normalize($mediaType);
        $multipart = $normalized === '*/*' || str_starts_with($normalized, 'multipart/');
        if ($multipart) {
            self::refuseFields($media, self::POSITIONAL_FIELDS, $where);
        }
        if (!$multipart && $normalized !== 'application/x-www-form-urlencoded') {
            return;
        }
        /** @var mixed $encoding */
        $encoding = $media['encoding'] ?? null;
        /** @var mixed $declaration */
        foreach (is_array($encoding) ? $encoding : [] as $property => $declaration) {
            if (is_array($declaration)) {
                self::refuseFields($declaration, ['encoding', ...self::POSITIONAL_FIELDS], sprintf('encoding "%s" of %s', (string) $property, $where));
            }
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
