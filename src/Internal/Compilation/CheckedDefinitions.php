<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Compilation;

/**
 * The `$defs` members whose shape has been checked already. Every schema of a
 * document carries the definitions it reaches, so the same body arrives once
 * per schema; the resolver hands out one array for it, and comparing that
 * array with itself costs nothing.
 *
 * @internal
 */
final class CheckedDefinitions
{
    /** @var array<array-key, mixed> */
    private array $bodies = [];

    public function has(int|string $name, mixed $body): bool
    {
        return array_key_exists($name, $this->bodies) && $this->bodies[$name] === $body;
    }

    public function add(int|string $name, mixed $body): void
    {
        $this->bodies[$name] = $body;
    }
}
