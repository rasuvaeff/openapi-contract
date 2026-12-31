<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Compilation;

use Rasuvaeff\OpenApiContract\Internal\Exception\UnsupportedDialect;
use Rasuvaeff\OpenApiContract\Internal\Reference\DocumentGraph;
use Rasuvaeff\OpenApiContract\Internal\Reference\JsonPointerResolver;
use Rasuvaeff\OpenApiContract\Internal\Schema\SchemaCompiler;
use Rasuvaeff\OpenApiContract\InvalidContract;
use Rasuvaeff\OpenApiContract\Limits;
use Rasuvaeff\OpenApiContract\Operation;
use Rasuvaeff\OpenApiContract\SchemaDialect;
use Rasuvaeff\OpenApiContract\UnknownOperation;
use Rasuvaeff\OpenApiContract\UnsupportedVersion;

/**
 * Compiles a raw OpenAPI document array into the operation list a Contract runs on.
 *
 * @psalm-import-type CompiledServer from ServerCompiler
 *
 * @internal
 */
final readonly class DocumentCompiler
{
    public function __construct(
        private CheckedDefinitions $checkedDefinitions = new CheckedDefinitions(),
    ) {}

    /**
     * @param array<string, mixed> $document
     * @param list<string>|null $only keys of the path operations to compile; null compiles the whole document
     */
    public function compile(array $document, ?DocumentGraph $graph = null, int $resolvedNodes = Limits::DEFAULT_RESOLVED_NODES, ?array $only = null): CompiledDocument
    {
        $version = $document['openapi'] ?? null;
        if (!is_string($version) || !preg_match('/^3\.([012])\.[0-9]+\z/', $version, $minor)) {
            throw UnsupportedVersion::forVersion(is_string($version) ? $version : 'missing');
        }
        $dialect = match ($minor[1]) {
            '0' => SchemaDialect::OpenApi30,
            '1' => SchemaDialect::OpenApi31,
            default => SchemaDialect::OpenApi32,
        };
        $this->assertDocumentDialect($document, $dialect);
        if ($dialect === SchemaDialect::OpenApi32) {
            $this->assertSelf($document);
        }
        if ($dialect === SchemaDialect::OpenApi30 && array_key_exists('webhooks', $document)) {
            // `webhooks` is a 3.1 keyword. Under 3.0 it is an unknown root
            // member, and this package refuses those rather than reading past
            // them (see assertDocumentDialect()).
            throw new InvalidContract('OpenAPI 3.0 does not support a webhooks object');
        }
        $paths = $document['paths'] ?? [];
        if (!is_array($paths)) {
            throw new InvalidContract('OpenAPI paths must be an object');
        }
        $rawWebhooks = $document['webhooks'] ?? [];
        if (!is_array($rawWebhooks)) {
            throw new InvalidContract('OpenAPI webhooks must be an object');
        }
        if ($paths === [] && $rawWebhooks === []) {
            // A 3.1 document may legally carry only `components` — it is the
            // *validator* that has nothing to work with, not the document
            // that is malformed, and the message should say which.
            throw new InvalidContract(
                'OpenAPI document must contain a non-empty paths or webhooks object: this package validates '
                . 'path and webhook operations, and a document declaring only components has none',
            );
        }

        if ($only !== null) {
            // only path operations are selectable: a webhook is validated by
            // name, never by the key of an operation a consumer calls
            $rawWebhooks = [];
        }

        $resolver = new JsonPointerResolver($document, $dialect, maximumResolvedNodes: $resolvedNodes, graph: $graph);
        $servers = new ServerCompiler();
        $rootServers = $servers->compile($document['servers'] ?? null);
        $securitySchemes = (new SecuritySchemeCompiler())->compile($document['components'] ?? null, $dialect, $resolver);
        $schemeNames = array_keys($securitySchemes);
        $requirements = new SecurityRequirementCompiler();
        $rootSecurity = array_key_exists('security', $document)
            ? $requirements->compile($document['security'], $schemeNames)
            : [];
        $schemas = new SchemaShape($this->checkedDefinitions);
        $messages = new MessageCompiler($schemas);
        $parameters = new ParameterCompiler($schemas, $messages);
        $compiler = new OperationCompiler($messages, $requirements, $dialect, $schemeNames, $rootSecurity);

        $operations = $this->paths($paths, $only, $dialect, $resolver, $parameters, $compiler, $rootServers);
        $webhooks = $this->webhooks($rawWebhooks, $dialect, $resolver, $parameters, $compiler, $operations);

        foreach ($only ?? [] as $key) {
            if (!isset($operations[$key])) {
                throw new UnknownOperation(sprintf('Operation "%s" is not present in the OpenAPI document', $key));
            }
        }

        if ($operations === [] && $webhooks === []) {
            // `paths` or `webhooks` was non-empty, so the document meant to
            // declare something. A contract with no operation answers `UnknownOperation`
            // to every request, which reads as "this request is wrong" when what
            // is wrong is the document.
            throw new InvalidContract('OpenAPI document declares no operations');
        }

        return new CompiledDocument(
            dialect: $dialect,
            operations: array_values($operations),
            webhooks: $webhooks,
            securitySchemes: $securitySchemes,
        );
    }

    /**
     * @param array<array-key, mixed> $paths
     * @param list<string>|null $only
     * @param list<CompiledServer> $rootServers
     * @return array<string, Operation>
     */
    private function paths(
        array $paths,
        ?array $only,
        SchemaDialect $dialect,
        JsonPointerResolver $resolver,
        ParameterCompiler $parameterCompiler,
        OperationCompiler $operationCompiler,
        array $rootServers,
    ): array {
        $serverCompiler = new ServerCompiler();
        $operations = [];
        $templates = [];
        /** @var mixed $pathItem */
        foreach ($paths as $path => $pathItem) {
            if (!is_string($path)) {
                throw new InvalidContract('OpenAPI paths keys must be strings');
            }
            $pathString = $path;
            if (str_starts_with($pathString, 'x-')) {
                continue;
            }
            if (!str_starts_with($pathString, '/')) {
                throw new InvalidContract(sprintf('OpenAPI path "%s" must start with /', $pathString));
            }
            if (!is_array($pathItem)) {
                throw new InvalidContract(sprintf('OpenAPI path item "%s" must be an object', $pathString));
            }
            /** @var array<array-key, mixed> $pathItem */
            if ($only !== null) {
                // before resolution: an unselected operation must not be able
                // to refuse the document through a reference of its own
                $pathItem = $this->selected($pathItem, $pathString, $only, $dialect);

                if ($pathItem === []) {
                    continue;
                }
            }
            $pathItem = $resolver->resolve($pathItem);

            if ($only !== null) {
                // again: a referenced Path Item shows its operations only now
                $pathItem = $this->selected($pathItem, $pathString, $only, $dialect);
            }
            $pathServers = $serverCompiler->compile($pathItem['servers'] ?? null, $rootServers);
            $pathParameters = $parameterCompiler->declarations($pathItem['parameters'] ?? null, sprintf('path item "%s"', $pathString));
            foreach (PathItemOperations::of($pathItem, $dialect, sprintf('path item "%s"', $pathString)) as ['method' => $method, 'field' => $field, 'raw' => $raw]) {
                if (!is_array($raw)) {
                    throw new InvalidContract(sprintf('Operation at %s %s must be an object', $method, $pathString));
                }
                /** @var array<array-key, mixed> $raw */
                $operationId = $operationCompiler->operationId($raw, sprintf('Operation at %s %s', $method, $pathString));
                $key = $operationId ?? $method . ' ' . $pathString;
                if (isset($operations[$key])) {
                    throw new InvalidContract(sprintf('Duplicate operation identity "%s"', $key));
                }
                $where = sprintf('operation %s %s', $method, $pathString);
                $rawParameters = $parameterCompiler->declarations($raw['parameters'] ?? null, $where);
                $normalizedTemplate = preg_replace('/\{[^{}]+\}/', '{}', $pathString);
                if (!is_string($normalizedTemplate)) {
                    throw new \LogicException('Path template normalization failed');
                }
                $templateKey = $method . ' ' . $normalizedTemplate;
                if (isset($templates[$templateKey]) && $templates[$templateKey] !== $pathString) {
                    throw new InvalidContract(sprintf(
                        'Ambiguous OpenAPI paths "%s" and "%s" for method %s',
                        $templates[$templateKey],
                        $pathString,
                        $method,
                    ));
                }
                $templates[$templateKey] = $pathString;
                $parameters = $parameterCompiler->compile($pathParameters, $rawParameters, $pathString, $method, $field, $dialect);
                $parameterCompiler->assertPathParameters($pathString, $parameters, $dialect);
                $servers = $serverCompiler->compile($raw['servers'] ?? null, $pathServers);
                $operations[$key] = $operationCompiler->compile(
                    key: $key,
                    operationId: $operationId,
                    method: $method,
                    path: $pathString,
                    raw: $raw,
                    parameters: $parameters,
                    servers: $servers,
                    where: $where,
                );
            }
        }

        return $operations;
    }

    /**
     * @param array<array-key, mixed> $rawWebhooks
     * @param array<string, Operation> $operations the path operations, whose keys are taken
     * @return array<string, list<Operation>>
     */
    private function webhooks(
        array $rawWebhooks,
        SchemaDialect $dialect,
        JsonPointerResolver $resolver,
        ParameterCompiler $parameterCompiler,
        OperationCompiler $operationCompiler,
        array $operations,
    ): array {
        /** @var array<string, true> $identities */
        $identities = [];
        /** @var array<string, list<Operation>> $webhooks */
        $webhooks = [];
        /** @var mixed $rawWebhook */
        foreach ($rawWebhooks as $name => $rawWebhook) {
            if (!is_string($name) || $name === '') {
                throw new InvalidContract('OpenAPI webhooks keys must be non-empty strings');
            }
            if (str_starts_with($name, 'x-')) {
                continue;
            }
            if (!is_array($rawWebhook)) {
                throw new InvalidContract(sprintf('OpenAPI webhook "%s" must be an object', $name));
            }
            /** @var array<array-key, mixed> $rawWebhook */
            $webhook = $resolver->resolve($rawWebhook);
            $webhookParameters = $parameterCompiler->declarations($webhook['parameters'] ?? null, sprintf('webhook "%s"', $name));
            $compiled = [];
            foreach (PathItemOperations::of($webhook, $dialect, sprintf('webhook "%s"', $name)) as ['method' => $method, 'field' => $field, 'raw' => $raw]) {
                if (!is_array($raw)) {
                    throw new InvalidContract(sprintf('Webhook operation at %s "%s" must be an object', $method, $name));
                }
                /** @var array<array-key, mixed> $raw */
                $operationId = $operationCompiler->operationId($raw, sprintf('Webhook operation at %s "%s"', $method, $name));
                // A webhook has no path for the fallback identity to be made
                // of, and its name is not a path: `WEBHOOK POST newPet` cannot
                // collide with `POST /newPet`.
                $key = $operationId ?? 'WEBHOOK ' . $method . ' ' . $name;
                if (isset($operations[$key]) || isset($identities[$key])) {
                    throw new InvalidContract(sprintf('Duplicate operation identity "%s"', $key));
                }
                $identities[$key] = true;
                $where = sprintf('webhook operation %s "%s"', $method, $name);
                $rawParameters = $parameterCompiler->declarations($raw['parameters'] ?? null, $where);
                $parameters = $parameterCompiler->compile($webhookParameters, $rawParameters, $name, $method, $field, $dialect, container: 'webhooks');
                foreach ($parameters as $parameter) {
                    if ($parameter['in'] === 'path') {
                        // Nothing in a delivery names a webhook but the
                        // receiver's own knowledge of it: there is no path
                        // template for a path parameter to be captured from.
                        throw new InvalidContract(sprintf('Webhook "%s" declares path parameter "%s", but a webhook has no path', $name, $parameter['name']));
                    }
                }
                $compiled[] = $operationCompiler->compile(
                    key: $key,
                    operationId: $operationId,
                    method: $method,
                    path: '',
                    raw: $raw,
                    parameters: $parameters,
                    servers: [],
                    where: $where,
                    webhook: $name,
                );
            }
            if ($compiled === []) {
                throw new InvalidContract(sprintf('OpenAPI webhook "%s" declares no operations', $name));
            }
            $webhooks[$name] = $compiled;
        }

        return $webhooks;
    }

    /**
     * The Path Item without the operations that are not in the selection;
     * empty when none of them is. A Path Item that is a reference keeps its
     * `$ref`: what it declares is not known before it is resolved.
     *
     * @param array<array-key, mixed> $pathItem
     * @param list<string> $only
     * @return array<array-key, mixed>
     */
    private function selected(array $pathItem, string $path, array $only, SchemaDialect $dialect): array
    {
        [$pathItem, $kept] = PathItemOperations::filter($pathItem, $dialect, static function (string $method, mixed $raw) use ($path, $only): bool {
            /** @var mixed $operationId */
            $operationId = is_array($raw) ? $raw['operationId'] ?? null : null;

            return in_array(is_string($operationId) ? $operationId : $method . ' ' . $path, $only, strict: true);
        });

        return $kept || array_key_exists('$ref', $pathItem) ? $pathItem : [];
    }

    /** @param array<string, mixed> $document */
    private function assertDocumentDialect(array $document, SchemaDialect $dialect): void
    {
        $value = $document['jsonSchemaDialect'] ?? null;
        if ($value === null) {
            return;
        }
        if (!is_string($value)) {
            throw UnsupportedDialect::forUri('non-string');
        }
        if (!in_array($value, SchemaCompiler::dialectUris($dialect), strict: true)) {
            throw UnsupportedDialect::forUri($value);
        }
    }

    /**
     * `$self` is the base every relative reference of the document is
     * resolved against, so one that cannot be read is an error even where
     * the document has no such reference.
     *
     * @param array<string, mixed> $document
     */
    private function assertSelf(array $document): void
    {
        if (!array_key_exists('$self', $document)) {
            return;
        }
        $self = $document['$self'];
        if (!is_string($self) || $self === '' || str_contains($self, '#')) {
            throw new InvalidContract('OpenAPI $self must be a URI reference without a fragment');
        }
    }
}
