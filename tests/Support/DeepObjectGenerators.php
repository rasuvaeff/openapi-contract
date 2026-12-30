<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Tests\Support;

use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;

final class DeepObjectGenerators
{
    /**
     * Lists and objects of strings, nested up to three levels, never empty: an empty
     * one has no pair on the wire.
     *
     * @return array<string, ArbitraryInterface>
     */
    public static function tree(): array
    {
        $container = static fn(ArbitraryInterface $member): ArbitraryInterface => Gen::frequency([
            [1, Gen::nonEmptyArrayOf($member, maxSize: 3)],
            [1, Gen::filter(Gen::dictOf(Gen::stringFrom('abcXYZ', minLength: 1, maxLength: 3), $member, maxSize: 3), static fn(array $value): bool => $value !== [])],
        ]);
        $leaf = Gen::stringOf(maxLength: 6);
        $inner = $container($leaf);
        $middle = $container(Gen::frequency([[1, $leaf], [1, $inner]]));

        return ['value' => $container(Gen::frequency([[1, $leaf], [1, $middle]]))];
    }
}
