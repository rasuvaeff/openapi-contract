<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Compilation;

use Rasuvaeff\OpenApiContract\InvalidContract;
use Rasuvaeff\OpenApiContract\Operation;
use Rasuvaeff\OpenApiContract\SchemaDialect;

/**
 * Compiles an Operation Object, of a path or of a webhook, once its parameters
 * and servers are known.
 *
 * @psalm-import-type CompiledParameter from Operation
 * @psalm-import-type CompiledServer from ServerCompiler
 *
 * @internal
 */
final readonly class OperationCompiler
{
    /**
     * Methods for which OAS 3.0 says `requestBody` "SHALL be ignored by
     * consumers". 3.1 permits it instead ("does not have well-defined
     * semantics and SHOULD be avoided"), so the rule is dialect-gated.
     *
     * @var list<string>
     */
    private const array BODYLESS_METHODS_IN_30 = ['DELETE', 'GET', 'HEAD'];

    /**
     * @param list<string> $securitySchemes names of the declared schemes
     * @param list<array<string, list<string>>> $rootSecurity
     */
    public function __construct(
        private MessageCompiler $messages,
        private SecurityRequirementCompiler $requirements,
        private SchemaDialect $dialect,
        private array $securitySchemes,
        private array $rootSecurity,
    ) {}

    /**
     * @param array<array-key, mixed> $operation
     * @return non-empty-string|null
     */
    public function operationId(array $operation, string $where): ?string
    {
        /** @var mixed $value */
        $value = $operation['operationId'] ?? null;
        if ($value === null) {
            return null;
        }
        if (is_string($value) && $value !== '') {
            return $value;
        }

        throw new InvalidContract(sprintf('%s has an invalid operationId', $where));
    }

    /**
     * @param non-empty-string|null $operationId
     * @param array<array-key, mixed> $raw
     * @param list<CompiledParameter> $parameters
     * @param list<CompiledServer> $servers
     * @param ?non-empty-string $webhook
     */
    public function compile(
        string $key,
        ?string $operationId,
        string $method,
        string $path,
        array $raw,
        array $parameters,
        array $servers,
        string $where,
        ?string $webhook = null,
    ): Operation {
        return new Operation(
            key: $key,
            operationId: $operationId,
            method: $method,
            path: $path,
            parameters: $parameters,
            requestBody: $this->dialect === SchemaDialect::OpenApi30 && in_array($method, self::BODYLESS_METHODS_IN_30, strict: true)
                ? []
                : $this->messages->requestBody($raw['requestBody'] ?? null, $where, $this->dialect),
            responses: $this->messages->responses($raw, $where, $this->dialect),
            security: array_key_exists('security', $raw)
                ? $this->requirements->compile($raw['security'], $this->securitySchemes)
                : $this->rootSecurity,
            servers: $servers,
            dialect: $this->dialect,
            webhook: $webhook,
            summary: $this->annotation($raw['summary'] ?? null),
            description: $this->annotation($raw['description'] ?? null),
            tags: $this->tags($raw['tags'] ?? null),
            deprecated: ($raw['deprecated'] ?? null) === true,
            extensions: $this->extensions($raw),
        );
    }

    /** An annotation that is not a string says nothing; it is never a reason to refuse a document. */
    private function annotation(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @return list<string> */
    private function tags(mixed $tags): array
    {
        return is_array($tags) ? array_values(array_filter($tags, static fn(mixed $tag): bool => is_string($tag) && $tag !== '')) : [];
    }

    /**
     * The `x-*` fields of the operation itself, as written.
     *
     * @param array<array-key, mixed> $operation
     * @return array<string, mixed>
     */
    private function extensions(array $operation): array
    {
        /** @var array<string, mixed> $extensions a name that starts with `x-` is a string */
        $extensions = array_filter($operation, static fn(int|string $name): bool => str_starts_with((string) $name, 'x-'), ARRAY_FILTER_USE_KEY);

        return $extensions;
    }
}
