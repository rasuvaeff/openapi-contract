<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Compilation;

use Rasuvaeff\OpenApiContract\InvalidContract;

/**
 * The two shapes every part of the compiler asks of a declaration.
 *
 * @internal
 */
final class DeclaredShape
{
    /**
     * @return array<array-key, mixed>
     */
    public static function object(mixed $value, string $where): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new InvalidContract(sprintf('OpenAPI %s must be an object', $where));
        }

        /** @var array<array-key, mixed> $value */
        return $value;
    }

    public static function assertBoolean(mixed $value, string $where, string $field): void
    {
        if ($value !== null && !is_bool($value)) {
            throw new InvalidContract(sprintf('OpenAPI %s of %s must be a boolean', $field, $where));
        }
    }
}
