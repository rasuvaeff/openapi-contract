<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Compilation;

use Rasuvaeff\OpenApiContract\Internal\Exception\UnsupportedDialect;
use Rasuvaeff\OpenApiContract\Internal\Reference\DocumentGraph;
use Rasuvaeff\OpenApiContract\Internal\Reference\JsonPointerResolver;
use Rasuvaeff\OpenApiContract\Internal\Schema\SchemaCompiler;
use Rasuvaeff\OpenApiContract\Internal\Serialization\ParameterKind;
use Rasuvaeff\OpenApiContract\Internal\Validation\SchemaValueDecoder;
use Rasuvaeff\OpenApiContract\InvalidContract;
use Rasuvaeff\OpenApiContract\Limits;
use Rasuvaeff\OpenApiContract\Operation;
use Rasuvaeff\OpenApiContract\SchemaDialect;
use Rasuvaeff\OpenApiContract\UnknownOperation;
use Rasuvaeff\OpenApiContract\UnsupportedSerialization;
use Rasuvaeff\OpenApiContract\UnsupportedVersion;

/**
 * Compiles a raw OpenAPI document array into the operation list a Contract runs on.
 *
 * @psalm-import-type CompiledParameter from Operation
 * @psalm-import-type CompiledRequestBody from Operation
 * @psalm-import-type CompiledResponses from Operation
 *
 * @internal
 */
final readonly class DocumentCompiler
{
    /**
     * Header parameters both specifications tell a consumer to ignore: HTTP
     * gives these three a meaning of their own, and OpenAPI describes them
     * elsewhere — content negotiation by the `content` map, authentication by
     * the security schemes.
     *
     * @var list<string>
     */
    private const array IGNORED_HEADER_PARAMETERS = ['accept', 'authorization', 'content-type'];

    /**
     * Methods for which OAS 3.0 says `requestBody` "SHALL be ignored by
     * consumers". 3.1 permits it instead ("does not have well-defined
     * semantics and SHOULD be avoided"), so the rule is dialect-gated.
     *
     * @var list<string>
     */
    private const array BODYLESS_METHODS_IN_30 = ['DELETE', 'GET', 'HEAD'];

    /** The nesting `json_encode` admits by default. */
    private const int MAXIMUM_SCHEMA_DEPTH = 512;

    /** Keywords whose value is one subschema. @var list<string> */
    private const array SINGLE_SUBSCHEMA_KEYWORDS = [
        'additionalProperties', 'items', 'not', 'propertyNames', 'if', 'then', 'else',
        'contains', 'unevaluatedProperties', 'unevaluatedItems',
    ];

    /** Keywords whose value is a list of subschemas. @var list<string> */
    private const array SUBSCHEMA_LIST_KEYWORDS = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];

    /** Keywords whose value is a map of subschemas. @var list<string> */
    private const array SUBSCHEMA_MAP_KEYWORDS = ['$defs', 'properties', 'patternProperties', 'dependentSchemas'];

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
        $rootServers = $this->servers($document['servers'] ?? null);
        $securitySchemes = (new SecuritySchemeCompiler())->compile($document['components'] ?? null, $dialect, $resolver);
        $schemeNames = array_keys($securitySchemes);
        $rootSecurity = array_key_exists('security', $document)
            ? $this->securityRequirements($document['security'], $schemeNames)
            : [];
        $operations = [];
        /** @var array<string, true> $identities */
        $identities = [];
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
            $pathServers = $this->servers($pathItem['servers'] ?? null, $rootServers);
            $pathParameters = $this->parameterList($pathItem['parameters'] ?? null, sprintf('path item "%s"', $pathString));
            foreach (PathItemOperations::of($pathItem, $dialect, sprintf('path item "%s"', $pathString)) as ['method' => $method, 'field' => $field, 'raw' => $raw]) {
                if (!is_array($raw)) {
                    throw new InvalidContract(sprintf('Operation at %s %s must be an object', $method, $pathString));
                }
                /** @var array<array-key, mixed> $raw */
                $operationId = $this->operationId($raw, sprintf('Operation at %s %s', $method, $pathString));
                $key = $operationId ?? $method . ' ' . $pathString;
                if (isset($identities[$key])) {
                    throw new InvalidContract(sprintf('Duplicate operation identity "%s"', $key));
                }
                $identities[$key] = true;
                $where = sprintf('operation %s %s', $method, $pathString);
                $rawParameters = $this->parameterList($raw['parameters'] ?? null, $where);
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
                $parameters = $this->parameters($pathParameters, $rawParameters, $pathString, $method, $field, $dialect);
                $this->assertPathParameters($pathString, $parameters, $dialect);
                $servers = $this->servers($raw['servers'] ?? null, $pathServers);
                $operations[$key] = new Operation(
                    key: $key,
                    operationId: $operationId,
                    method: $method,
                    path: $pathString,
                    parameters: $parameters,
                    requestBody: $dialect === SchemaDialect::OpenApi30 && in_array($method, self::BODYLESS_METHODS_IN_30, strict: true)
                        ? []
                        : $this->requestBody($raw['requestBody'] ?? null, $where, $dialect),
                    responses: $this->resolvedResponses($raw, $where, $dialect),
                    security: array_key_exists('security', $raw)
                        ? $this->securityRequirements($raw['security'], $schemeNames)
                        : $rootSecurity,
                    servers: $servers,
                    dialect: $dialect,
                    summary: $this->annotation($raw['summary'] ?? null),
                    description: $this->annotation($raw['description'] ?? null),
                    tags: $this->tags($raw['tags'] ?? null),
                    deprecated: ($raw['deprecated'] ?? null) === true,
                    extensions: $this->extensions($raw),
                );
            }
        }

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
            $webhookParameters = $this->parameterList($webhook['parameters'] ?? null, sprintf('webhook "%s"', $name));
            $compiled = [];
            foreach (PathItemOperations::of($webhook, $dialect, sprintf('webhook "%s"', $name)) as ['method' => $method, 'field' => $field, 'raw' => $raw]) {
                if (!is_array($raw)) {
                    throw new InvalidContract(sprintf('Webhook operation at %s "%s" must be an object', $method, $name));
                }
                /** @var array<array-key, mixed> $raw */
                $operationId = $this->operationId($raw, sprintf('Webhook operation at %s "%s"', $method, $name));
                // A webhook has no path for the fallback identity to be made
                // of, and its name is not a path: `WEBHOOK POST newPet` cannot
                // collide with `POST /newPet`.
                $key = $operationId ?? 'WEBHOOK ' . $method . ' ' . $name;
                if (isset($identities[$key])) {
                    throw new InvalidContract(sprintf('Duplicate operation identity "%s"', $key));
                }
                $identities[$key] = true;
                $where = sprintf('webhook operation %s "%s"', $method, $name);
                $rawParameters = $this->parameterList($raw['parameters'] ?? null, $where);
                $parameters = $this->parameters($webhookParameters, $rawParameters, $name, $method, $field, $dialect, container: 'webhooks');
                foreach ($parameters as $parameter) {
                    if ($parameter['in'] === 'path') {
                        // Nothing in a delivery names a webhook but the
                        // receiver's own knowledge of it: there is no path
                        // template for a path parameter to be captured from.
                        throw new InvalidContract(sprintf('Webhook "%s" declares path parameter "%s", but a webhook has no path', $name, $parameter['name']));
                    }
                }
                $compiled[] = new Operation(
                    key: $key,
                    operationId: $operationId,
                    method: $method,
                    path: '',
                    parameters: $parameters,
                    requestBody: $this->requestBody($raw['requestBody'] ?? null, $where, $dialect),
                    responses: $this->resolvedResponses($raw, $where, $dialect),
                    security: array_key_exists('security', $raw)
                        ? $this->securityRequirements($raw['security'], $schemeNames)
                        : $rootSecurity,
                    servers: [],
                    dialect: $dialect,
                    webhook: $name,
                    summary: $this->annotation($raw['summary'] ?? null),
                    description: $this->annotation($raw['description'] ?? null),
                    tags: $this->tags($raw['tags'] ?? null),
                    deprecated: ($raw['deprecated'] ?? null) === true,
                    extensions: $this->extensions($raw),
                );
            }
            if ($compiled === []) {
                throw new InvalidContract(sprintf('OpenAPI webhook "%s" declares no operations', $name));
            }
            $webhooks[$name] = $compiled;
        }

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
        return array_filter($operation, static fn(int|string $name): bool => is_string($name) && str_starts_with($name, 'x-'), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param array<array-key, mixed> $operation
     * @return non-empty-string|null
     */
    private function operationId(array $operation, string $where): ?string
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

    /**
     * @param list<array{scheme: null|non-empty-string, host: null|non-empty-string, port: null|int, base: non-empty-string}>|null $fallback the servers to answer when none are declared; the any-host server when null
     * @return list<array{scheme: null|non-empty-string, host: null|non-empty-string, port: null|int, base: non-empty-string}>
     */
    private function servers(mixed $servers, ?array $fallback = null): array
    {
        if (!is_array($servers) || $servers === []) {
            return $fallback ?? [['scheme' => null, 'host' => null, 'port' => null, 'base' => '/']];
        }
        $compiled = [];
        /** @var mixed $server */
        foreach ($servers as $server) {
            if (!is_array($server)) {
                throw new InvalidContract('OpenAPI server must contain a URL');
            }
            $url = $server['url'] ?? null;
            if (!is_string($url) || $url === '') {
                throw new InvalidContract('OpenAPI server must contain a URL');
            }
            $compiled[] = $this->compileServerUrl($this->substituteServerVariables($url, $server['variables'] ?? null), $url);
        }

        return $compiled;
    }

    private function substituteServerVariables(string $url, mixed $variables): string
    {
        if (preg_match_all('/\{([^{}]+)\}/', $url, $matches) === false) {
            throw new \LogicException('Server URL template parsing failed');
        }
        /** @var list<string> $placeholders */
        $placeholders = $matches[1];
        if ($placeholders === []) {
            return $url;
        }
        if (!is_array($variables) || array_is_list($variables)) {
            throw new InvalidContract(sprintf('OpenAPI server URL "%s" uses variables but declares no variables object', $url));
        }
        foreach ($placeholders as $name) {
            $variable = $variables[$name] ?? null;
            if (!is_array($variable)) {
                throw new InvalidContract(sprintf('OpenAPI server URL "%s" uses undeclared variable "%s"', $url, $name));
            }
            $default = $variable['default'] ?? null;
            if (!is_string($default)) {
                throw new InvalidContract(sprintf('OpenAPI server variable "%s" must declare a string default', $name));
            }
            if (array_key_exists('enum', $variable)) {
                $enum = $variable['enum'];
                if (!is_array($enum) || $enum === [] || !array_is_list($enum)) {
                    throw new InvalidContract(sprintf('OpenAPI server variable "%s" enum must be a non-empty list', $name));
                }
                if (!in_array($default, $enum, strict: true)) {
                    throw new InvalidContract(sprintf('OpenAPI server variable "%s" default must be one of its enum values', $name));
                }
            }
            $url = str_replace('{' . $name . '}', $default, $url);
        }

        return $url;
    }

    /**
     * @return array{scheme: null|non-empty-string, host: null|non-empty-string, port: null|int, base: non-empty-string}
     */
    private function compileServerUrl(string $url, string $original): array
    {
        if (preg_match('~^[A-Za-z][A-Za-z0-9+.\-]*+://~', $url) === 1) {
            $parts = parse_url($url);
            if ($parts === false || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
                throw new InvalidContract(sprintf('OpenAPI server URL "%s" has an unsupported form', $original));
            }
            $scheme = strtolower($parts['scheme'] ?? '');
            if (!in_array($scheme, ['http', 'https'], strict: true)) {
                throw new InvalidContract(sprintf('OpenAPI server URL "%s" uses unsupported scheme "%s"', $original, $scheme));
            }
            $host = strtolower($parts['host'] ?? '');
            if ($host === '') {
                throw new InvalidContract(sprintf('OpenAPI server URL "%s" must contain a host', $original));
            }

            return [
                'scheme' => $scheme,
                'host' => $host,
                'port' => $parts['port'] ?? null,
                'base' => $this->serverBase($parts['path'] ?? ''),
            ];
        }
        if (!str_starts_with($url, '/') || str_starts_with($url, '//') || str_contains($url, '?') || str_contains($url, '#')) {
            throw new InvalidContract(sprintf('OpenAPI server URL "%s" has an unsupported form', $original));
        }

        return ['scheme' => null, 'host' => null, 'port' => null, 'base' => $this->serverBase($url)];
    }

    /**
     * @return non-empty-string
     */
    private function serverBase(string $path): string
    {
        $base = rtrim($path, '/');

        return $base === '' ? '/' : $base;
    }

    /** RFC 6901: `~` and `/` are the only characters a pointer token escapes. */
    private function escapePointer(string $value): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $value);
    }

    /**
     * @param array<array-key, mixed> $path
     * @param array<array-key, mixed> $operation
     * @return list<CompiledParameter>
     */
    private function parameters(
        array $path,
        array $operation,
        string $pathString,
        string $method,
        array $field,
        SchemaDialect $dialect,
        string $container = 'paths',
    ): array {
        // A Path Item's parameters and an Operation's are merged for lookup,
        // but they live at different pointers; the merged position is not one
        // a reader can find in their document.
        $sources = [
            [
                sprintf('/%s/%s/parameters', $container, $this->escapePointer($pathString)),
                sprintf('path item "%s"', $pathString),
                array_values($path),
            ],
            [
                sprintf('/%s/%s/%s/parameters', $container, $this->escapePointer($pathString), implode('/', array_map($this->escapePointer(...), $field))),
                sprintf('operation %s %s', $method, $pathString),
                array_values($operation),
            ],
        ];
        $result = [];
        foreach ($sources as [$pointer, $label, $declarations]) {
            // A parameter is unique by name and location. Across the two lists
            // the Operation's declaration replaces the Path Item's, which is
            // what the specification prescribes; twice inside ONE list it is
            // an ambiguity nobody can resolve, and reading the last silently
            // dropped whichever declaration was stricter.
            $declared = [];
            foreach (array_keys($declarations) as $index) {
                foreach ($this->parameter($declarations[$index], sprintf('%s/%d', $pointer, $index), $dialect) as $key => $parameter) {
                    if (in_array($key, $declared, strict: true)) {
                        throw new InvalidContract(sprintf(
                            'Duplicate OpenAPI parameter "%s" in %s of %s',
                            $parameter['name'],
                            $parameter['in'],
                            $label,
                        ));
                    }
                    $declared[] = $key;
                    $result[$key] = $parameter;
                }
            }
        }

        QueryStringParameter::assertAlone($result, sprintf('operation %s %s', $method, $pathString));

        return array_values($result);
    }

    /**
     * @param non-empty-string $specPointer
     * @return array<string, CompiledParameter>
     */
    private function parameter(mixed $raw, string $specPointer, SchemaDialect $dialect): array
    {
        if (!is_array($raw)) {
            throw new InvalidContract('OpenAPI parameter must be an object');
        }
        $name = $raw['name'] ?? null;
        $in = $raw['in'] ?? null;
        if (!is_string($name) || $name === '' || !is_string($in) || !in_array($in, $this->parameterLocations($dialect), strict: true)) {
            throw new InvalidContract('OpenAPI parameter must have a valid name and location');
        }
        if ($in === 'header' && in_array(strtolower($name), self::IGNORED_HEADER_PARAMETERS, strict: true)) {
            // "the parameter definition SHALL be ignored" — both dialects, in
            // the same words. Enforcing it turned a conforming request into
            // three violations, and a document that declares `Authorization`
            // as a header parameter (a common habit) into one that demands the
            // header everywhere.
            return [];
        }
        if ($in === 'querystring') {
            return ['querystring:' . $name => $this->queryStringParameter($name, $raw, $specPointer, $dialect)];
        }
        /** @var mixed $schemaValue */
        $schemaValue = $raw['schema'] ?? null;
        $schema = $this->resolvedSchema($schemaValue);
        $key = $in . ':' . ($in === 'header' ? strtolower($name) : $name);
        /** @var mixed $styleValue */
        $styleValue = $raw['style'] ?? null;
        /** @var mixed $explodeValue */
        $explodeValue = $raw['explode'] ?? null;
        $style = is_string($styleValue) ? $styleValue : ($in === 'query' || $in === 'cookie' ? 'form' : 'simple');
        $this->assertSupportedStyle($name, $in, $style, $raw, $dialect);
        // A flag written as the string "true" used to read as its default,
        // which made a required parameter optional — the one-bit form of a
        // declaration that says something wrong ending up weaker than one that
        // says nothing.
        $position = sprintf('parameter "%s"', $name);
        $this->assertBoolean($raw['required'] ?? null, $position, 'required');
        $this->assertBoolean($explodeValue, $position, 'explode');
        $this->assertBoolean($raw['allowReserved'] ?? null, $position, 'allowReserved');
        /** @var CompiledParameter $parameter */
        $parameter = [
            'name' => $name,
            'in' => $in,
            'required' => ($raw['required'] ?? false) === true,
            'style' => $style,
            'explode' => is_bool($explodeValue) ? $explodeValue : in_array($style, ['form', 'cookie'], strict: true),
            'allowReserved' => ($raw['allowReserved'] ?? false) === true,
            'schema' => $schema,
            ...is_string($raw['description'] ?? null) ? ['description' => $raw['description']] : [],
            ...is_bool($raw['deprecated'] ?? null) ? ['deprecated' => $raw['deprecated']] : [],
            ...array_key_exists('example', $raw) ? ['example' => $raw['example']] : [],
            ...array_key_exists('examples', $raw) ? ['examples' => $this->namedExamples($name, $raw['examples'])] : [],
            'specPointer' => $specPointer,
        ];
        if ($style === 'cookie' && !$parameter['explode'] && (new SchemaValueDecoder())->kind($schema) !== ParameterKind::Scalar) {
            // The comma that would join the items is not a legal cookie octet.
            throw new UnsupportedSerialization(sprintf('Parameter "%s" of style "cookie" must not declare explode: false for an array or an object', $name));
        }

        return [$key => $parameter];
    }

    /** @return list<string> */
    private function parameterLocations(SchemaDialect $dialect): array
    {
        return ['path', 'query', 'header', 'cookie', ...$dialect === SchemaDialect::OpenApi32 ? ['querystring'] : []];
    }

    /**
     * The whole query string as one value. `schema` repeats the one `content`
     * declares, so a consumer reads it where every parameter has it; the
     * serialization fields hold their defaults and are not applied.
     *
     * @param non-empty-string $name
     * @param array<array-key, mixed> $raw
     * @param non-empty-string $specPointer
     * @return CompiledParameter
     */
    private function queryStringParameter(string $name, array $raw, string $specPointer, SchemaDialect $dialect): array
    {
        $position = sprintf('parameter "%s"', $name);
        $this->assertBoolean($raw['required'] ?? null, $position, 'required');
        $content = QueryStringParameter::content($name, $raw);
        $this->assertContent($content, $position, $dialect);
        $mediaType = array_key_first($content);
        $media = $this->object($content[$mediaType], $position);
        $schema = $this->resolvedSchema($media['schema'] ?? null);
        /** @var array<array-key, mixed> $encoding `assertContent()` has checked the shape */
        $encoding = $media['encoding'] ?? [];
        QueryStringParameter::assertSupported($name, $mediaType, $schema, $encoding);
        if (array_key_exists('itemSchema', $media)) {
            throw new UnsupportedSerialization(sprintf('OpenAPI itemSchema of media type "%s" of %s is not supported', $mediaType, $position));
        }
        /** @var CompiledParameter $parameter */
        $parameter = [
            'name' => $name,
            'in' => 'querystring',
            'required' => ($raw['required'] ?? false) === true,
            'style' => 'form',
            'explode' => true,
            'allowReserved' => false,
            'schema' => $schema,
            'content' => $content,
            ...is_string($raw['description'] ?? null) ? ['description' => $raw['description']] : [],
            ...is_bool($raw['deprecated'] ?? null) ? ['deprecated' => $raw['deprecated']] : [],
            ...array_key_exists('example', $raw) ? ['example' => $raw['example']] : [],
            ...array_key_exists('examples', $raw) ? ['examples' => $this->namedExamples($name, $raw['examples'])] : [],
            'specPointer' => $specPointer,
        ];

        return $parameter;
    }

    /**
     * @return array<string, mixed>
     */
    private function namedExamples(string $name, mixed $examples): array
    {
        if (!is_array($examples)) {
            throw new InvalidContract(sprintf('OpenAPI parameter "%s" examples must be a map of named examples', $name));
        }
        foreach (array_keys($examples) as $exampleName) {
            if (!is_string($exampleName)) {
                throw new InvalidContract(sprintf('OpenAPI parameter "%s" examples must be a map of named examples', $name));
            }
        }

        /** @var array<string, mixed> $examples */
        return $examples;
    }

    /**
     * @param list<CompiledParameter> $parameters
     */
    private function assertPathParameters(string $template, array $parameters, SchemaDialect $dialect): void
    {
        $matched = preg_match_all('/\{([^{}]+)\}/', $template, $matches);
        if ($matched === false) {
            throw new \LogicException('Path template parsing failed');
        }
        /** @var list<string> $placeholders */
        $placeholders = $matches[1] ?? [];
        if ($dialect === SchemaDialect::OpenApi32 && $placeholders !== array_unique($placeholders)) {
            // Spelled out since 3.2; the versions before it say nothing.
            throw new InvalidContract(sprintf('Path template "%s" names a path parameter more than once', $template));
        }
        $declared = [];
        foreach ($parameters as $parameter) {
            if ($parameter['in'] !== 'path') {
                continue;
            }
            if (!in_array($parameter['name'], $placeholders, strict: true)) {
                throw new InvalidContract(sprintf(
                    'Path parameter "%s" is not present in template "%s"',
                    $parameter['name'],
                    $template,
                ));
            }
            if (!$parameter['required']) {
                throw new InvalidContract(sprintf(
                    'Path parameter "%s" in template "%s" must declare required: true',
                    $parameter['name'],
                    $template,
                ));
            }
            $declared[] = $parameter['name'];
        }
        foreach ($placeholders as $placeholder) {
            if (!in_array($placeholder, $declared, strict: true)) {
                throw new InvalidContract(sprintf(
                    'Path template "%s" has no path parameter named "%s"',
                    $template,
                    $placeholder,
                ));
            }
        }
    }

    /** @param array<array-key, mixed> $parameter */
    private function assertSupportedStyle(string $name, string $in, string $style, array $parameter, SchemaDialect $dialect): void
    {
        if (array_key_exists('content', $parameter)) {
            throw new UnsupportedSerialization(sprintf('Parameter "%s" uses unsupported content serialization', $name));
        }
        $supported = match ($in) {
            'path' => ['simple', 'label', 'matrix'],
            'query' => ['form', 'spaceDelimited', 'pipeDelimited', 'deepObject'],
            'header' => ['simple'],
            'cookie' => $dialect === SchemaDialect::OpenApi32 ? ['form', 'cookie'] : ['form'],
            default => [],
        };
        if (!in_array($style, $supported, strict: true)) {
            throw new UnsupportedSerialization(sprintf('Parameter "%s" uses unsupported %s style "%s"', $name, $in, $style));
        }
    }

    /**
     * The Request Body Object an operation declares, resolved and checked.
     *
     * A declaration this compiler cannot read is rejected here rather than
     * folded into "no body declared": the response side has always been
     * fail-closed about the same shapes, and a document cannot mean one thing
     * in one direction and nothing in the other.
     *
     * @return CompiledRequestBody
     */
    private function requestBody(mixed $value, string $where, SchemaDialect $dialect): array
    {
        if ($value === null) {
            return [];
        }
        $body = $this->object($value, sprintf('requestBody of %s', $where));
        $this->assertBoolean($body['required'] ?? null, sprintf('requestBody of %s', $where), 'required');
        $this->assertContent($body['content'] ?? null, sprintf('requestBody of %s', $where), $dialect);

        // The two assertions above are what the shape promises.
        /** @var CompiledRequestBody $body */
        return $body;
    }

    /** @return array<string, mixed> */
    private function resolvedSchema(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value)) {
            throw new InvalidContract('OpenAPI parameter schema must be an object');
        }
        // The empty schema decodes to the empty array, which is a list to
        // `array_is_list()` and the Schema Object with no keywords to us.
        if ($value !== [] && array_is_list($value)) {
            throw new InvalidContract('OpenAPI parameter schema must be an object');
        }
        $schema = $value;
        foreach (array_keys($schema) as $key) {
            if (!is_string($key)) {
                throw new InvalidContract('OpenAPI schema keys must be strings');
            }
        }
        $this->assertEncodable($schema, 'OpenAPI parameter schema');
        $this->assertSchemaShape($schema, 'parameter schema');

        /** @var array<string, mixed> $schema */
        return $schema;
    }

    /**
     * `responses` is REQUIRED in 3.0 and optional since 3.1. Left out, it
     * declares no response, so every status is an undeclared one.
     *
     * @param array<array-key, mixed> $operation
     * @return CompiledResponses
     */
    private function resolvedResponses(array $operation, string $where, SchemaDialect $dialect): array
    {
        if ($dialect !== SchemaDialect::OpenApi30 && !array_key_exists('responses', $operation)) {
            return [];
        }
        $value = $operation['responses'] ?? null;
        if (!is_array($value) || $value === []) {
            throw new InvalidContract('Operation responses must be an object');
        }
        $result = [];
        /** @var mixed $response */
        foreach ($value as $key => $response) {
            if (is_string($key) && str_starts_with($key, 'x-')) {
                continue;
            }
            if (!is_array($response)) {
                throw new InvalidContract(sprintf('Response "%s" must be an object', (string) $key));
            }
            $resolved = $response;
            $position = sprintf('response "%s" of %s', (string) $key, $where);
            $this->assertContent($resolved['content'] ?? null, $position, $dialect);
            $this->assertHeaders($resolved['headers'] ?? null, $position);
            $result[$key] = $resolved;
        }
        if ($result === []) {
            throw new InvalidContract(sprintf('Responses of %s must declare at least one response', $where));
        }

        // The two assertions in the loop are what the shape promises.
        /** @var CompiledResponses $result */
        return $result;
    }

    /**
     * The `parameters` a Path Item or an Operation declares. A value that is
     * not a list of declarations used to be read as an empty one, which turned
     * a malformed document into a weaker contract than a silent one.
     *
     * @return list<mixed>
     */
    private function parameterList(mixed $value, string $where): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidContract(sprintf('OpenAPI parameters of %s must be a list', $where));
        }

        return $value;
    }

    /**
     * Every Media Type Object a `content` map declares, down to the schemas
     * the validators read out of it: a shape checked here cannot surprise a
     * validator halfway through a request.
     */
    private function assertContent(mixed $content, string $where, SchemaDialect $dialect): void
    {
        if ($content === null) {
            return;
        }
        /** @var mixed $definition */
        foreach ($this->object($content, sprintf('content of %s', $where)) as $mediaType => $definition) {
            if (!is_string($mediaType)) {
                throw new InvalidContract(sprintf('OpenAPI content keys of %s must be media type strings', $where));
            }
            $position = sprintf('media type "%s" of %s', $mediaType, $where);
            $media = $this->object($definition, $position);
            if ($dialect === SchemaDialect::OpenApi32) {
                SequentialMedia::assertSupported($media, $mediaType, $position);
                $this->assertSchema($media['itemSchema'] ?? null, 'itemSchema of ' . $position);
                /** @var mixed $declaration */
                foreach (SequentialMedia::isPositional($mediaType) ? SequentialMedia::positionalEncodings($media, $position) : [] as $field => $declaration) {
                    $this->assertEncodingObject($declaration, sprintf('%s of %s', $field, $position));
                }
            }
            $this->assertSchema($media['schema'] ?? null, $position);
            $this->assertEncoding($media['encoding'] ?? null, $position);
        }
    }

    /** Encoding Objects, and the Header Objects they declare for a multipart part. */
    private function assertEncoding(mixed $encoding, string $where): void
    {
        if ($encoding === null) {
            return;
        }
        /** @var mixed $declaration */
        foreach ($this->object($encoding, sprintf('encoding of %s', $where)) as $property => $declaration) {
            if (!is_string($property)) {
                throw new InvalidContract(sprintf('OpenAPI encoding keys of %s must be property name strings', $where));
            }
            $this->assertEncodingObject($declaration, sprintf('encoding "%s" of %s', $property, $where));
        }
    }

    private function assertEncodingObject(mixed $declaration, string $where): void
    {
        $this->assertHeaders($this->object($declaration, $where)['headers'] ?? null, $where);
    }

    private function assertHeaders(mixed $headers, string $where): void
    {
        if ($headers === null) {
            return;
        }
        /** @var mixed $header */
        foreach ($this->object($headers, sprintf('headers of %s', $where)) as $name => $header) {
            if (!is_string($name)) {
                throw new InvalidContract(sprintf('OpenAPI header names of %s must be strings', $where));
            }
            $position = sprintf('header "%s" of %s', $name, $where);
            $declaration = $this->object($header, $position);
            $this->assertBoolean($declaration['required'] ?? null, $position, 'required');
            $this->assertSchema($declaration['schema'] ?? null, $position);
        }
    }

    /**
     * A Schema Object as the validators may read it: absent, one of the two
     * boolean schemas, or a keyword map. A list — the shape `schema: []`
     * decodes to — is none of those, and used to reach the value decoder at
     * request time, where it left as a bare `InvalidArgumentException` in one
     * direction and as "nothing declared" in the other.
     */
    private function assertSchema(mixed $schema, string $where): void
    {
        if ($schema === null || is_bool($schema)) {
            return;
        }
        $object = $this->object($schema, sprintf('schema of %s', $where));
        if (is_array($object['$defs'] ?? null)) {
            $this->assertDefinitions($object['$defs'], $where);
            unset($object['$defs']);
        }
        // Encoding first bounds the depth of what follows: `json_encode`
        // refuses a structure deeper than 512 levels, so the recursive walk
        // below cannot be handed one that would exhaust the stack.
        $this->assertEncodable($object, sprintf('OpenAPI schema of %s', $where));
        $this->assertSchemaShape($object, $where);
    }

    /**
     * Every subschema the validators will read, checked where the document is
     * compiled rather than on the first message that happens to reach it.
     *
     * A nested `items` or `properties` member used to be read lazily, inside a
     * validator, where an unreadable one surfaced as "this message cannot be
     * deserialized" — the document's defect blamed on the traffic.
     *
     * @param array<array-key, mixed> $schema
     */
    private function assertSchemaShape(array $schema, string $where): void
    {
        foreach (array_keys($schema) as $key) {
            if (!is_string($key)) {
                throw new InvalidContract(sprintf('OpenAPI schema keys of %s must be strings', $where));
            }
        }
        foreach (self::SINGLE_SUBSCHEMA_KEYWORDS as $keyword) {
            if (array_key_exists($keyword, $schema)) {
                $this->assertSubschema($schema[$keyword], sprintf('%s of %s', $keyword, $where));
            }
        }
        foreach (self::SUBSCHEMA_LIST_KEYWORDS as $keyword) {
            if (!array_key_exists($keyword, $schema)) {
                continue;
            }
            $members = $schema[$keyword];
            if (!is_array($members) || !array_is_list($members)) {
                throw new InvalidContract(sprintf('OpenAPI %s of %s must be a list of schemas', $keyword, $where));
            }
            foreach (array_keys($members) as $index) {
                $this->assertSubschema($members[$index], sprintf('%s[%d] of %s', $keyword, $index, $where));
            }
        }
        foreach (self::SUBSCHEMA_MAP_KEYWORDS as $keyword) {
            if (!array_key_exists($keyword, $schema)) {
                continue;
            }
            // A member name is whatever the document wrote — PHP turns a
            // numeric-string key into an integer, and that is a legal name,
            // so only the member's own shape is checked here.
            /** @var mixed $member */
            foreach ($this->object($schema[$keyword], sprintf('%s of %s', $keyword, $where)) as $name => $member) {
                $this->assertSubschema($member, sprintf('%s "%s" of %s', $keyword, (string) $name, $where));
            }
        }
    }

    private function assertSubschema(mixed $schema, string $where): void
    {
        if (is_bool($schema)) {
            return;
        }

        $this->assertSchemaShape($this->object($schema, $where), $where);
    }

    /**
     * The definitions of a schema, each checked the first time the document
     * shows it: a large document repeats a few hundred of them in thousands
     * of schemas.
     */
    private function assertDefinitions(mixed $definitions, string $where): void
    {
        /** @var mixed $definition */
        foreach ($this->object($definitions, sprintf('$defs of %s', $where)) as $name => $definition) {
            if ($this->checkedDefinitions->has($name, $definition)) {
                continue;
            }
            // Two levels fewer than a schema may have: the map and its key.
            $this->assertEncodable($definition, sprintf('OpenAPI schema of %s', $where), depth: self::MAXIMUM_SCHEMA_DEPTH - 2);
            $this->assertSubschema($definition, sprintf('$defs "%s" of %s', (string) $name, $where));
            $this->checkedDefinitions->add($name, $definition);
        }
    }

    /**
     * A schema the validation backend can be handed at all. Everything on the
     * way to it — the compilation cache key, the directional rewrite, the
     * backend's own parse — goes through `json_encode`, which cannot express
     * `NAN`/`INF` (YAML spells both) or a malformed UTF-8 string. Discovering
     * that on the first request that happens to use the schema turned a
     * document defect into a raw `JsonException` out of a validate call.
     *
     * @param int<1, 512> $depth
     */
    private function assertEncodable(mixed $schema, string $where, int $depth = self::MAXIMUM_SCHEMA_DEPTH): void
    {
        try {
            json_encode($schema, JSON_THROW_ON_ERROR, $depth);
        } catch (\JsonException $exception) {
            throw new InvalidContract(sprintf('%s cannot be encoded for validation: %s', $where, $exception->getMessage()), $exception->getCode(), previous: $exception);
        }
    }

    private function assertBoolean(mixed $value, string $where, string $field): void
    {
        if ($value !== null && !is_bool($value)) {
            throw new InvalidContract(sprintf('OpenAPI %s of %s must be a boolean', $field, $where));
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private function object(mixed $value, string $where): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new InvalidContract(sprintf('OpenAPI %s must be an object', $where));
        }

        /** @var array<array-key, mixed> $value */
        return $value;
    }

    /**
     * @param list<string> $securitySchemes
     * @return list<array<string, list<string>>>
     */
    private function securityRequirements(mixed $value, array $securitySchemes): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidContract('OpenAPI security must be a list of requirement objects');
        }
        /** @var list<mixed> $value */
        $result = [];
        foreach (array_keys($value) as $index) {
            /** @var mixed $requirementValue */
            $requirementValue = $value[$index];
            if (!is_array($requirementValue)) {
                throw new InvalidContract('OpenAPI security requirement must be an object');
            }
            if ($requirementValue !== [] && array_is_list($requirementValue)) {
                throw new InvalidContract('OpenAPI security requirement must be an object');
            }
            $requirement = $requirementValue;
            $normalized = [];
            /** @var mixed $scopes */
            foreach ($requirement as $name => $scopes) {
                if (!is_string($name) || $name === '' || !in_array($name, $securitySchemes, strict: true)) {
                    throw new InvalidContract(sprintf('OpenAPI security requirement references unknown scheme "%s"', (string) $name));
                }
                if (!is_array($scopes) || !array_is_list($scopes)) {
                    throw new InvalidContract(sprintf('OpenAPI security scopes for "%s" must be a list', $name));
                }
                /** @var mixed $scope */
                foreach ($scopes as $scope) {
                    if (!is_string($scope)) {
                        throw new InvalidContract(sprintf('OpenAPI security scopes for "%s" must contain strings', $name));
                    }
                }
                /** @var list<string> $scopes */
                $normalized[$name] = $scopes;
            }
            $result[] = $normalized;
        }

        return $result;
    }
}
