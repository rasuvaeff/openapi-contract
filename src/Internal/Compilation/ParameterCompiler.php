<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Compilation;

use Rasuvaeff\OpenApiContract\Internal\Serialization\ParameterKind;
use Rasuvaeff\OpenApiContract\Internal\Validation\SchemaValueDecoder;
use Rasuvaeff\OpenApiContract\InvalidContract;
use Rasuvaeff\OpenApiContract\Operation;
use Rasuvaeff\OpenApiContract\SchemaDialect;
use Rasuvaeff\OpenApiContract\UnsupportedSerialization;

/**
 * Compiles the `parameters` of a Path Item and an operation.
 *
 * @psalm-import-type CompiledParameter from Operation
 *
 * @internal
 */
final readonly class ParameterCompiler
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

    public function __construct(
        private SchemaShape $schemas,
        private MessageCompiler $messages,
    ) {}

    /**
     * @param array<array-key, mixed> $path
     * @param array<array-key, mixed> $operation
     * @return list<CompiledParameter>
     */
    public function compile(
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
     * The `parameters` a Path Item or an Operation declares. A value that is
     * not a list of declarations used to be read as an empty one, which turned
     * a malformed document into a weaker contract than a silent one.
     *
     * @return list<mixed>
     */
    public function declarations(mixed $value, string $where): array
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
     * @param list<CompiledParameter> $parameters
     */
    public function assertPathParameters(string $template, array $parameters, SchemaDialect $dialect): void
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
        $schema = $this->schemas->parameterSchema($schemaValue);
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
        DeclaredShape::assertBoolean($raw['required'] ?? null, $position, 'required');
        DeclaredShape::assertBoolean($explodeValue, $position, 'explode');
        DeclaredShape::assertBoolean($raw['allowReserved'] ?? null, $position, 'allowReserved');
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
        DeclaredShape::assertBoolean($raw['required'] ?? null, $position, 'required');
        $content = QueryStringParameter::content($name, $raw);
        $this->messages->assertContent($content, $position, $dialect);
        $mediaType = array_key_first($content);
        $media = DeclaredShape::object($content[$mediaType], $position);
        $schema = $this->schemas->parameterSchema($media['schema'] ?? null);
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

    /** RFC 6901: `~` and `/` are the only characters a pointer token escapes. */
    private function escapePointer(string $value): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $value);
    }
}
