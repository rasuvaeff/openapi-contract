<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Validation;

use Psr\Http\Message\RequestInterface;
use Rasuvaeff\OpenApiContract\Internal\Compilation\SequentialMedia;
use Rasuvaeff\OpenApiContract\Internal\Schema\SchemaValidator;
use Rasuvaeff\OpenApiContract\Internal\Serialization\DuplicateParameterValue;
use Rasuvaeff\OpenApiContract\Internal\Serialization\ParameterCodec;
use Rasuvaeff\OpenApiContract\Internal\Serialization\ParameterKind;
use Rasuvaeff\OpenApiContract\Internal\Serialization\ParameterStyle;
use Rasuvaeff\OpenApiContract\InvalidContract;
use Rasuvaeff\OpenApiContract\Limits;
use Rasuvaeff\OpenApiContract\MatchedOperation;
use Rasuvaeff\OpenApiContract\SchemaDialect;
use Rasuvaeff\OpenApiContract\SchemaDirection;
use Rasuvaeff\OpenApiContract\ValidationResult;
use Rasuvaeff\OpenApiContract\Violation;

/**
 * @psalm-import-type CompiledParameter from \Rasuvaeff\OpenApiContract\Operation
 *
 * @internal
 */
final readonly class RequestValidator
{
    use MessageReading;

    private ParameterCodec $parameters;

    /**
     * A header field value is not percent-encoded, so it is not decoded.
     * {@see ParameterCodec::__construct()} for why the asymmetry is
     * deliberate rather than a gap.
     */
    private ParameterCodec $headerParameters;

    /**
     * A cookie string joins its pairs with `;`, not `&`; the value is still
     * percent-decoded, see {@see codecFor()}.
     */
    private ParameterCodec $cookieParameters;

    /** `style: cookie` (OAS 3.2): the same pairs, and the value as it travels. */
    private ParameterCodec $rawCookieParameters;

    private SchemaValueDecoder $values;

    private FormUrlencodedBodyDecoder $forms;

    private DeepObjectDecoder $deepObjects;

    private MultipartBodyDecoder $multipart;

    private SequentialBodyDecoder $sequences;

    /**
     * The schema validator is the one collaborator worth sharing: it caches
     * compilations, and a contract validates the same handful of schemas on
     * every request. The rest are stateless and built here rather than taken
     * as parameters, so a caller cannot hand in a decoder that does not use
     * the same validator.
     */
    public function __construct(private Limits $limits, private SchemaValidator $schemas = new SchemaValidator())
    {
        $this->parameters = new ParameterCodec();
        $this->headerParameters = new ParameterCodec(percentEncoded: false);
        $this->cookieParameters = new ParameterCodec(pairSeparator: ';');
        $this->rawCookieParameters = new ParameterCodec(percentEncoded: false, pairSeparator: ';');
        $this->values = new SchemaValueDecoder();
        $this->forms = new FormUrlencodedBodyDecoder();
        $this->deepObjects = new DeepObjectDecoder();
        $this->multipart = new MultipartBodyDecoder(schemas: $this->schemas);
        $this->sequences = new SequentialBodyDecoder();
    }

    public function validate(
        MatchedOperation $matched,
        RequestInterface $request,
        SchemaDialect $dialect,
    ): ValidationResult {
        $violations = [];
        $query = $this->formEncodedQuery($request->getUri()->getQuery());
        foreach ($matched->operation->parameters as $parameter) {
            $wire = $this->parameterWire($parameter, $matched, $request, $query);
            // Compiled at the declaration, where a Path Item's parameters and
            // an Operation's are still distinguishable.
            $pointer = $parameter['specPointer'];
            if ($wire === null) {
                if ($parameter['required']) {
                    $violations[] = new Violation(
                        code: 'request.parameter.missing',
                        operation: $matched->operation->key,
                        location: $parameter['in'],
                        instancePath: $parameter['name'],
                        specPointer: $pointer,
                        expected: 'required parameter',
                        actual: null,
                        message: sprintf('Required %s parameter "%s" is missing', $parameter['in'], $parameter['name']),
                    );
                }
                continue;
            }

            try {
                /** @var mixed $value */
                $value = match (true) {
                    $parameter['in'] === 'querystring' => $this->queryStringValue($parameter, $wire),
                    $parameter['style'] === 'deepObject' => $this->deepObjects->decode($parameter['name'], $wire, $parameter['schema'], $parameter['schema']),
                    default => WireTypes::of($parameter['schema'])->coerce($this->codecFor($parameter)->parse(
                        name: $parameter['name'],
                        wire: $wire,
                        style: $this->style($parameter['style']),
                        explode: $parameter['explode'],
                        kind: $this->kind($parameter['schema']),
                    ), $parameter['schema']),
                };
                if (!$this->schemas->isValid($value, $parameter['schema'], $dialect)) {
                    $violations[] = new Violation(
                        code: 'request.parameter.schema',
                        operation: $matched->operation->key,
                        location: $parameter['in'],
                        instancePath: $parameter['name'],
                        specPointer: $pointer . $this->schemaField($parameter),
                        expected: $parameter['schema'],
                        actual: $value,
                        message: sprintf('%s parameter "%s" does not match its schema', ucfirst($parameter['in']), $parameter['name']),
                    );
                }
            } catch (InvalidContract $exception) {
                // A document this package cannot support is a contract error,
                // not something the request did wrong; `InvalidContract`
                // extends `InvalidArgumentException`, so without this it would
                // be reported as a deserialization violation.
                throw $exception;
            } catch (DuplicateParameterValue) {
                $violations[] = new Violation(
                    code: 'request.parameter.duplicate',
                    operation: $matched->operation->key,
                    location: $parameter['in'],
                    instancePath: $parameter['name'],
                    specPointer: $pointer,
                    expected: 'a single value',
                    actual: $wire,
                    message: sprintf('%s parameter "%s" occurs more than once', ucfirst($parameter['in']), $parameter['name']),
                );
            } catch (\InvalidArgumentException|BodyDecodingFailed|\JsonException) {
                $violations[] = new Violation(
                    code: 'request.parameter.serialization',
                    operation: $matched->operation->key,
                    location: $parameter['in'],
                    instancePath: $parameter['name'],
                    specPointer: $pointer,
                    expected: $parameter['style'],
                    actual: $wire,
                    message: sprintf('%s parameter "%s" cannot be deserialized', ucfirst($parameter['in']), $parameter['name']),
                );
            }
        }

        return new ValidationResult([...$violations, ...$this->validateBody($matched, $request, $dialect)]);
    }

    /**
     * @param CompiledParameter $parameter
     */
    private function parameterWire(array $parameter, MatchedOperation $matched, RequestInterface $request, string $query): ?string
    {
        return match ($parameter['in']) {
            'path' => $matched->pathParameters[$parameter['name']] ?? null,
            'header' => $this->headerWire($parameter, $request),
            'query' => $this->queryWire($parameter, $matched, $query),
            'cookie' => $this->cookieWire($parameter, $matched, $request->getHeaderLine('Cookie')),
            // An empty query and an absent one are the same string in PSR-7.
            'querystring' => $request->getUri()->getQuery() === '' ? null : $request->getUri()->getQuery(),
        };
    }

    /**
     * The whole query string as one value of the media type `content`
     * declares. `+` is a space in a form and nowhere else.
     *
     * @param CompiledParameter $parameter
     * @throws BodyDecodingFailed|\JsonException
     */
    private function queryStringValue(array $parameter, string $query): mixed
    {
        $schema = $parameter['schema'];
        foreach ($parameter['content'] ?? [] as $mediaType => $definition) {
            if (MediaType::isJson($mediaType)) {
                return json_decode(rawurldecode($query), depth: 64, flags: JSON_THROW_ON_ERROR);
            }
            if ($schema !== [] && MediaType::normalize($mediaType) === 'application/x-www-form-urlencoded') {
                /** @var array<string, mixed> $encoding `DocumentCompiler` has checked the shape */
                $encoding = $definition['encoding'] ?? [];

                return $this->forms->decode($query, $schema, $encoding);
            }
        }

        return rawurldecode($query);
    }

    /** @param CompiledParameter $parameter */
    private function schemaField(array $parameter): string
    {
        $mediaType = array_key_first($parameter['content'] ?? []);

        return ($mediaType === null ? '' : '/content/' . $this->escape($mediaType)) . '/schema';
    }

    /**
     * A query string is `application/x-www-form-urlencoded` content, where
     * `+` spells a space — that is what an HTML form submits over GET, and
     * what every SAPI hands the application. Folding it into `%20` once, at
     * the only boundary where the rule applies, keeps the rest of the
     * parameter path a pure percent-decoder and keeps the form body decoder,
     * which has always done this, from being the only place that agrees with
     * the server.
     *
     * A path segment, a header and a cookie are not form-encoded, so they do
     * not pass through here.
     */
    private function formEncodedQuery(string $query): string
    {
        return str_replace('+', '%20', $query);
    }

    /**
     * @param CompiledParameter $parameter
     */
    private function headerWire(array $parameter, RequestInterface $request): ?string
    {
        if (!$request->hasHeader($parameter['name'])) {
            return null;
        }
        $wire = $request->getHeaderLine($parameter['name']);
        if ($this->kind($parameter['schema']) === ParameterKind::Scalar) {
            return $wire;
        }

        return $this->parameters->withoutHeaderWhitespace($wire);
    }

    /**
     * A cookie keeps the percent-decoding a header loses: every SAPI decodes
     * `$_COOKIE`, so an encoded cookie value is one the application receives
     * decoded too, and reading it raw would disagree with the server the way
     * decoding a header disagrees with the client. `style: cookie` is the
     * document saying otherwise.
     *
     * @param CompiledParameter $parameter
     */
    private function codecFor(array $parameter): ParameterCodec
    {
        return match ($parameter['in']) {
            'header' => $this->headerParameters,
            'cookie' => $parameter['style'] === 'cookie' ? $this->rawCookieParameters : $this->cookieParameters,
            default => $this->parameters,
        };
    }

    /**
     * @param CompiledParameter $parameter
     */
    private function queryWire(array $parameter, MatchedOperation $matched, string $query): ?string
    {
        if ($query === '') {
            return null;
        }
        if ($parameter['style'] === 'deepObject') {
            return $this->filterPairs($query, static fn(string $key): bool => DeepObjectDecoder::claims($parameter['name'], $key));
        }
        if ($parameter['explode'] && $this->kind($parameter['schema']) === ParameterKind::Object) {
            if (($parameter['schema']['additionalProperties'] ?? true) !== false) {
                return $this->filterPairs($query, fn(string $key): bool => !$this->isSiblings($key, $matched, $parameter));
            }

            $properties = $this->propertyNames($parameter['schema']);

            return $this->filterPairs($query, static fn(string $key): bool => in_array($key, $properties, strict: true));
        }

        return $this->filterPairs($query, static fn(string $key): bool => $key === $parameter['name']);
    }

    /**
     * The cookie string split into its pairs by the validator itself, on `;`
     * and the optional whitespace RFC 6265 puts after it — never on `&`,
     * which is a legal cookie-octet: `sid=abc&def` is one cookie with a
     * seven-character value, and it is what `$_COOKIE['sid']` holds.
     *
     * @param CompiledParameter $parameter
     */
    private function cookieWire(array $parameter, MatchedOperation $matched, string $cookie): ?string
    {
        if ($cookie === '') {
            return null;
        }
        $wire = preg_replace('/;\s*/', ';', $cookie);
        if (!is_string($wire)) {
            return null;
        }
        if ($parameter['explode'] && $this->kind($parameter['schema']) === ParameterKind::Object) {
            if (($parameter['schema']['additionalProperties'] ?? true) !== false) {
                return $this->filterPairs($wire, fn(string $key): bool => !$this->isSiblings($key, $matched, $parameter), ';', $parameter['style'] !== 'cookie');
            }

            $properties = $this->propertyNames($parameter['schema']);

            return $this->filterPairs($wire, static fn(string $key): bool => in_array($key, $properties, strict: true), ';', $parameter['style'] !== 'cookie');
        }

        return $this->filterPairs($wire, static fn(string $key): bool => $key === $parameter['name'], ';', $parameter['style'] !== 'cookie');
    }

    /**
     * Whether another parameter in the same location declares the pair. An open
     * object cannot tell an undeclared pair from a stray one — that ambiguity
     * is the style's, not ours — but a pair that a sibling parameter declares
     * is certainly not part of this object.
     *
     * @param CompiledParameter $parameter
     */
    private function isSiblings(string $key, MatchedOperation $matched, array $parameter): bool
    {
        foreach ($matched->operation->parameters as $sibling) {
            if ($sibling['in'] !== $parameter['in'] || $sibling['name'] === $parameter['name']) {
                continue;
            }
            if ($sibling['style'] === 'deepObject' ? DeepObjectDecoder::claims($sibling['name'], $key) : $sibling['name'] === $key) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param callable(string): bool $accept
     * @param non-empty-string $separator
     */
    private function filterPairs(string $wire, callable $accept, string $separator = '&', bool $percentEncoded = true): ?string
    {
        $accepted = [];
        foreach (explode($separator, $wire) as $pair) {
            $key = explode('=', $pair, 2)[0];
            $key = $percentEncoded ? rawurldecode($key) : $key;
            if ($accept($key)) {
                $accepted[] = $pair;
            }
        }

        return $accepted === [] ? null : implode($separator, $accepted);
    }

    /**
     * @return list<Violation>
     */
    private function validateBody(MatchedOperation $matched, RequestInterface $request, SchemaDialect $dialect): array
    {
        $requestBody = $matched->operation->requestBody;
        if ($requestBody === []) {
            return [];
        }
        $required = ($requestBody['required'] ?? false) === true;
        $content = $requestBody['content'] ?? null;
        if (!is_array($content)) {
            return [$this->bodyViolation($matched, 'request.body.media_type', 'Request body has no supported content definition')];
        }

        try {
            $body = $this->bodyContents($request, $this->limits->messageBodyBytes);
        } catch (MessageBodyUnreadable) {
            return [$this->bodyViolation(
                $matched,
                'request.body.unreadable',
                'Request body stream could not be read',
                'stream that made no progress',
            )];
        } catch (MessageBodyTooLarge) {
            return [$this->bodyViolation(
                $matched,
                'request.body.too_large',
                sprintf('Request body exceeds %d bytes', $this->limits->messageBodyBytes),
                'body exceeds validation byte budget',
            )];
        }
        if ($body === null) {
            return [$this->bodyViolation(
                $matched,
                'request.body.non_seekable',
                'Request body stream must be seekable for validation',
                'non-seekable body stream',
            )];
        }
        if ($body === '') {
            return $required ? [$this->bodyViolation($matched, 'request.body.missing', 'Required request body is missing')] : [];
        }
        $mediaType = $this->mediaTypeOf($request);
        $definition = $this->mediaDefinition($content, $mediaType);
        if ($definition === null) {
            return [$this->bodyViolation($matched, 'request.body.media_type', sprintf('Request media type "%s" is not declared', $mediaType))];
        }
        if ($this->declaresNothingValid($definition)) {
            return [$this->bodyViolation($matched, 'request.body.schema', 'Request body does not match its schema')];
        }
        if ($dialect === SchemaDialect::OpenApi32 && SequentialMedia::isList($definition, $mediaType)) {
            return $this->validateList($matched, $request, $mediaType, $body, $definition, $dialect);
        }
        if (!MediaType::isJson($mediaType) && $mediaType !== 'application/x-www-form-urlencoded' && !str_starts_with($mediaType, 'multipart/')) {
            return $this->validateOpaqueBody($matched, $mediaType, $body, $definition, $dialect);
        }
        /** @var mixed $schemaValue */
        $schemaValue = $this->constrainingSchema($definition);
        $schema = $this->values->schema($schemaValue);

        try {
            /** @var mixed $encodingValue */
            $encodingValue = $definition['encoding'] ?? [];
            $encoding = is_array($encodingValue) ? $encodingValue : [];
            if (MediaType::isJson($mediaType)) {
                /** @var null|bool|int|float|string|array<array-key, mixed>|\stdClass $value */
                $value = json_decode($body, depth: 64, flags: JSON_THROW_ON_ERROR);
            } elseif ($mediaType === 'application/x-www-form-urlencoded') {
                $value = $this->forms->decode($body, $schema ?? [], $encoding);
            } else {
                $value = $this->multipart->decode($body, $request->getHeaderLine('Content-Type'), $schema ?? [], $encoding, $dialect);
            }
        } catch (\JsonException) {
            return [$this->bodyViolation($matched, 'request.body.json', 'Request body is not valid JSON')];
        } catch (BodyDecodingFailed $exception) {
            return [$this->bodyViolation($matched, 'request.body.decode', $exception->getMessage())];
        }
        if ($schema !== null) {
            return $this->bodySchemaViolations(
                'Request',
                $matched,
                $this->operationPointer($matched) . '/requestBody/content/' . $this->escape($mediaType) . '/schema',
                $schema,
                $this->schemas->failures($value, $schema, $dialect),
            );
        }

        return [];
    }

    /**
     * @param array<array-key, mixed> $definition
     * @return list<Violation>
     */
    private function validateList(MatchedOperation $matched, RequestInterface $request, string $mediaType, string $body, array $definition, SchemaDialect $dialect): array
    {
        try {
            $items = SequentialMedia::isPositional($mediaType)
                ? $this->multipart->decodeList($body, $request->getHeaderLine('Content-Type'), $definition, $dialect)
                : $this->sequences->decode($body, $mediaType);
        } catch (BodyDecodingFailed $exception) {
            return [$this->bodyViolation($matched, 'request.body.decode', $exception->getMessage())];
        }

        return $this->listViolations(
            'Request',
            $matched,
            $this->operationPointer($matched) . '/requestBody/content/' . $this->escape($mediaType),
            $definition,
            $items,
            $dialect,
            SchemaDirection::Request,
        );
    }

    /**
     * A declared non-JSON, non-form media type is validated as far as its
     * schema allows: the body is opaque without a schema, the raw payload is
     * the string value of a string-typed schema, and any other schema cannot
     * be evaluated against an undecoded payload.
     *
     * @param array<array-key, mixed> $definition
     * @return list<Violation>
     */
    private function validateOpaqueBody(MatchedOperation $matched, string $mediaType, string $body, array $definition, SchemaDialect $dialect): array
    {
        return match (OpaqueBodyVerdict::of($this->declaredSchema($definition), $body, $this->schemas, $dialect, SchemaDirection::Request)) {
            OpaqueBodyVerdict::Opaque, OpaqueBodyVerdict::Valid => [],
            OpaqueBodyVerdict::Unsupported => [$this->bodyViolation($matched, 'request.body.unsupported', sprintf('Request media type "%s" cannot be validated against a non-string schema', $mediaType), $mediaType)],
            OpaqueBodyVerdict::Invalid => [$this->bodyViolation($matched, 'request.body.schema', 'Request body does not match its schema', $body)],
        };
    }

    private function bodyViolation(MatchedOperation $matched, string $code, string $message, mixed $actual = null): Violation
    {
        return new Violation(
            code: $code,
            operation: $matched->operation->key,
            location: 'body',
            instancePath: '$',
            specPointer: $this->operationPointer($matched) . '/requestBody',
            expected: $matched->operation->requestBody,
            actual: $actual,
            message: $message,
        );
    }

    /**
     * The declared schema with the unconstrained boolean `true` folded into
     * "nothing declared". `false` is handled before this, where it belongs:
     * it is a schema that admits no body at all.
     *
     * @param array<array-key, mixed> $definition
     */
    private function constrainingSchema(array $definition): mixed
    {
        /** @var mixed $schema */
        $schema = $definition['schema'] ?? null;

        return $schema === true ? null : $schema;
    }

    /** @param array<string, mixed> $schema */
    private function kind(array $schema): ParameterKind
    {
        return WireTypes::of($schema)->kind($schema);
    }

    private function style(string $style): ParameterStyle
    {
        return match ($style) {
            'simple' => ParameterStyle::Simple,
            'label' => ParameterStyle::Label,
            'matrix' => ParameterStyle::Matrix,
            'form', 'cookie' => ParameterStyle::Form,
            'spaceDelimited' => ParameterStyle::SpaceDelimited,
            'pipeDelimited' => ParameterStyle::PipeDelimited,
            default => throw new \LogicException(sprintf('Unsupported compiled parameter style "%s"', $style)),
        };
    }

    /**
     * @param array<string, mixed> $schema
     * @return list<string>
     */
    private function propertyNames(array $schema): array
    {
        $properties = $schema['properties'] ?? null;
        if (!is_array($properties)) {
            return [];
        }

        $names = [];
        foreach (array_keys($properties) as $name) {
            if (is_string($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

}
