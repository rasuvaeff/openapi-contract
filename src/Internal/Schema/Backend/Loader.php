<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Schema\Backend;

use Opis\JsonSchema\JsonPointer;
use Opis\JsonSchema\Schema;
use Opis\JsonSchema\SchemaLoader;
use Opis\JsonSchema\Uri;

/**
 * The backend's loader with one addition: schemas loaded into a *scope* share
 * the definitions registered in it, so a definition is parsed once and not
 * once per schema that refers to it. A `#/$defs/<name>` met inside a scope is
 * looked up among the scope's definitions; every other reference, and every
 * schema loaded outside a scope, is the backend's own business.
 *
 * @internal
 */
final class Loader extends SchemaLoader
{
    /** @var array<string, array<array-key, Schema>> definitions by scope URI and name */
    private array $definitions = [];

    /**
     * @param string $scope the scope's URI, ending in an empty fragment
     */
    public function loadInScope(\stdClass $schema, string $scope): Schema
    {
        $base = Uri::parse($scope);
        // Nothing inside a scope is looked up by pointer, so every schema may
        // take the scope's own.
        $this->handleObject($schema, null, $base, $base, [], $this->parser->defaultDraftVersion(), $scope);

        return $this->checkExistingObject($schema) ?? throw new \LogicException('The backend did not register the schema');
    }

    public function define(string $scope, int|string $name, Schema $schema): void
    {
        $this->definitions[$scope][$name] = $schema;
    }

    #[\Override]
    public function loadSchemaById(Uri $uri): ?Schema
    {
        $scope = explode('#', (string) $uri)[0] . '#';
        if (!isset($this->definitions[$scope])) {
            return parent::loadSchemaById($uri);
        }

        return $this->definitions[$scope][self::definitionName('#' . ($uri->fragment() ?? '')) ?? ''] ?? null;
    }

    /**
     * The definition a reference names, or null when it is not a reference to
     * a member of the root's `$defs`.
     */
    public static function definitionName(string $reference): ?string
    {
        $path = str_starts_with($reference, '#') ? JsonPointer::parse(substr($reference, 1))?->path() ?? [] : [];

        return count($path) === 2 && $path[0] === '$defs' ? $path[1] : null;
    }
}
