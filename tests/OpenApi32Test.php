<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Tests;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Rasuvaeff\OpenApiContract\Contract;
use Rasuvaeff\OpenApiContract\Internal\Compilation\DeclaredShape;
use Rasuvaeff\OpenApiContract\Internal\Compilation\DocumentCompiler;
use Rasuvaeff\OpenApiContract\Internal\Compilation\MessageCompiler;
use Rasuvaeff\OpenApiContract\Internal\Compilation\OperationCompiler;
use Rasuvaeff\OpenApiContract\Internal\Compilation\OperationSchemas;
use Rasuvaeff\OpenApiContract\Internal\Compilation\ParameterCompiler;
use Rasuvaeff\OpenApiContract\Internal\Compilation\PathItemOperations;
use Rasuvaeff\OpenApiContract\Internal\Compilation\QueryStringParameter;
use Rasuvaeff\OpenApiContract\Internal\Compilation\SchemaShape;
use Rasuvaeff\OpenApiContract\Internal\Compilation\SecurityRequirementCompiler;
use Rasuvaeff\OpenApiContract\Internal\Compilation\SecuritySchemeCompiler;
use Rasuvaeff\OpenApiContract\Internal\Compilation\SequentialMedia;
use Rasuvaeff\OpenApiContract\Internal\Compilation\ServerCompiler;
use Rasuvaeff\OpenApiContract\Internal\Exception\UnsupportedDialect;
use Rasuvaeff\OpenApiContract\Internal\Exception\UnsupportedReference;
use Rasuvaeff\OpenApiContract\Internal\Exception\UnsupportedSchema;
use Rasuvaeff\OpenApiContract\Internal\Reference\JsonPointerResolver;
use Rasuvaeff\OpenApiContract\Internal\Schema\SchemaCompiler;
use Rasuvaeff\OpenApiContract\Internal\Schema\SchemaValidator;
use Rasuvaeff\OpenApiContract\Internal\Validation\MessageReading;
use Rasuvaeff\OpenApiContract\Internal\Validation\RequestValidator;
use Rasuvaeff\OpenApiContract\InvalidContract;
use Rasuvaeff\OpenApiContract\Operation;
use Rasuvaeff\OpenApiContract\SchemaDialect;
use Rasuvaeff\OpenApiContract\Tests\Support\Refusal;
use Rasuvaeff\OpenApiContract\UnsupportedSerialization;
use Rasuvaeff\OpenApiContract\UnsupportedVersion;
use Rasuvaeff\OpenApiContract\ValidationResult;
use Rasuvaeff\OpenApiContract\ValidationResultFormatter;
use Rasuvaeff\OpenApiContract\Violation;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(OperationSchemas::class)]
#[Covers(Contract::class)]
#[Covers(DocumentCompiler::class)]
#[Covers(DeclaredShape::class)]
#[Covers(MessageCompiler::class)]
#[Covers(OperationCompiler::class)]
#[Covers(ParameterCompiler::class)]
#[Covers(SchemaShape::class)]
#[Covers(SecurityRequirementCompiler::class)]
#[Covers(ServerCompiler::class)]
#[Covers(PathItemOperations::class)]
#[Covers(QueryStringParameter::class)]
#[Covers(SequentialMedia::class)]
#[Covers(SecuritySchemeCompiler::class)]
#[Covers(JsonPointerResolver::class)]
#[Covers(SchemaCompiler::class)]
#[Covers(SchemaValidator::class)]
#[Covers(RequestValidator::class)]
#[Covers(MessageReading::class)]
#[Covers(ValidationResultFormatter::class)]
final class OpenApi32Test
{
    private const array OK = ['200' => ['description' => 'ok']];

    private const array FILTER = [
        'type' => 'object',
        'required' => ['a'],
        'additionalProperties' => false,
        'properties' => ['a' => ['type' => 'integer'], 'tags' => ['type' => 'array', 'items' => ['type' => 'string']]],
    ];

    private const string FORM = 'application/x-www-form-urlencoded';

    public function theVersionDecidesTheDialectWhateverItsPatch(): void
    {
        foreach (['3.0.4' => SchemaDialect::OpenApi30, '3.1.2' => SchemaDialect::OpenApi31, '3.2.0' => SchemaDialect::OpenApi32, '3.2.17' => SchemaDialect::OpenApi32] as $version => $dialect) {
            $contract = Contract::fromArray(self::document(['get' => ['responses' => self::OK]], version: $version));

            Assert::same($contract->operation('GET /x')->dialect, $dialect);
        }
        foreach (['3.3.0', '3.2', "3.2.0\n", '3.20.0'] as $version) {
            Assert::same(
                Refusal::of(fn() => Contract::fromArray(self::document(['get' => ['responses' => self::OK]], version: $version)))[0],
                UnsupportedVersion::class,
            );
        }
    }

    public function compilesQueryAndAdditionalOperations(): void
    {
        $contract = Contract::fromArray(self::document([
            'additionalOperations' => ['LINK' => ['responses' => self::OK], 'purge' => ['operationId' => 'purge', 'responses' => self::OK]],
            'query' => ['requestBody' => $this->json(self::FILTER), 'responses' => self::OK],
            'get' => ['responses' => self::OK],
        ]));

        Assert::same(
            array_map(static fn(Operation $operation): string => $operation->key . '|' . $operation->method, $contract->operations()),
            ['GET /x|GET', 'QUERY /x|QUERY', 'LINK /x|LINK', 'purge|purge'],
        );
        Assert::true($contract->validateRequest($this->request('QUERY', body: '{"a":1}'))->isValid());
        $violation = $this->single($contract->validateRequest($this->request('query', body: '{"a":"x"}')));
        Assert::same($violation->specPointer, '/paths/~1x/query/requestBody/content/application~1json/schema');
    }

    public function anAdditionalMethodIsMatchedInItsOwnCaseOnly(): void
    {
        $contract = Contract::fromArray(self::document(['additionalOperations' => [
            'LINK' => ['operationId' => 'upper', 'responses' => self::OK],
            'link' => ['operationId' => 'lower', 'responses' => self::OK],
        ], 'get' => ['operationId' => 'read', 'responses' => self::OK]]));

        Assert::same($contract->requireMatch($this->request('LINK'))->operation->key, 'upper');
        Assert::same($contract->requireMatch($this->request('link'))->operation->key, 'lower');
        Assert::null($contract->match($this->request('Link')));
        Assert::same($contract->requireMatch($this->request('Get'))->operation->key, 'read');
        Assert::same(Refusal::of(fn() => $contract->requireMatch($this->request('Link')))[1], 'No operation matches Link /x');
        Assert::same($this->single($contract->validateRequest($this->request('Link')))->message, 'No operation matches Link /x');
    }

    public function pointsIntoTheAdditionalOperationsMap(): void
    {
        $contract = Contract::fromArray(self::document(['additionalOperations' => ['LINK' => [
            'parameters' => [['name' => 'q', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer']]],
            'requestBody' => $this->json(self::FILTER),
            'responses' => ['200' => ['content' => ['application/json' => ['schema' => self::FILTER]]]],
        ]]]));

        $request = $contract->validateRequest($this->request('LINK', body: '{"a":"x"}'));
        Assert::same(
            array_map(static fn(Violation $violation): string => $violation->specPointer, $request->violations),
            ['/paths/~1x/additionalOperations/LINK/parameters/0', '/paths/~1x/additionalOperations/LINK/requestBody/content/application~1json/schema'],
        );
        $response = $contract->validateResponse('LINK /x', new Response(200, ['Content-Type' => 'application/json'], '{"a":"x"}'));
        Assert::string($this->single($response)->specPointer)->contains('/paths/~1x/additionalOperations/LINK/responses/200/');
    }

    public function webhooksDeclareTheNewMethodsToo(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.2.0', 'webhooks' => ['changed' => [
            'query' => ['responses' => self::OK],
            'additionalOperations' => ['NOTIFY' => ['requestBody' => $this->json(self::FILTER), 'responses' => self::OK]],
        ]]]);

        Assert::same(
            array_map(static fn(Operation $operation): string => $operation->key, $contract->webhooks()['changed']),
            ['WEBHOOK QUERY changed', 'WEBHOOK NOTIFY changed'],
        );
        Assert::true($contract->validateWebhook('changed', $this->request('query'))->isValid());
        Assert::true($contract->validateWebhook('changed', $this->request('NOTIFY', body: '{"a":1}'))->isValid());
        Assert::same(
            $this->single($contract->validateWebhook('changed', $this->request('notify')))->message,
            'Webhook "changed" declares no operation for method notify',
        );
        Assert::same(
            $this->single($contract->validateWebhook('changed', $this->request('NOTIFY', body: '{"a":"x"}')))->specPointer,
            '/webhooks/changed/additionalOperations/NOTIFY/requestBody/content/application~1json/schema',
        );
    }

    public function selectsAmongTheNewMethods(): void
    {
        $item = [
            'query' => ['responses' => self::OK],
            'get' => ['responses' => 'broken'],
            'additionalOperations' => ['LINK' => ['responses' => self::OK], 'BROKEN' => ['responses' => 'broken'], 'POST' => []],
        ];
        $keys = static fn(Contract $contract): array => array_map(static fn(Operation $operation): string => $operation->key, $contract->operations());

        Assert::same($keys(Contract::fromArray(self::document($item), only: ['QUERY /x'])), ['QUERY /x']);
        Assert::same($keys(Contract::fromArray(self::document($item), only: ['LINK /x'])), ['LINK /x']);
        $broken = ['parameters' => 'broken', 'get' => [], 'additionalOperations' => ['LINK' => []]];
        $document = self::document($item);
        Assert::same($keys(Contract::fromArray(['paths' => $document['paths'] + ['/broken' => $broken]] + $document, only: ['LINK /x'])), ['LINK /x']);
        $referenced = self::document(['$ref' => '#/components/pathItems/Item'], ['components' => ['pathItems' => ['Item' => $item]]]);
        Assert::same($keys(Contract::fromArray($referenced, only: ['LINK /x'])), ['LINK /x']);
    }

    public function anEarlierVersionReadsPastTheNewFields(): void
    {
        $item = [
            'get' => ['responses' => ['200' => ['description' => 'ok', 'content' => ['application/jsonl' => ['itemSchema' => self::FILTER]]]]],
            'query' => 'not an operation',
            'additionalOperations' => 'not a map',
        ];
        foreach (['3.0.3', '3.1.0'] as $version) {
            $contract = Contract::fromArray(self::document($item, ['$self' => 'https://e.com/a#b'], version: $version));

            Assert::same(count($contract->operations()), 1);
            Assert::null($contract->match($this->request('QUERY')));
            Assert::same(Contract::fromArray(self::document($item, version: $version), only: ['GET /x'])->operations()[0]->key, 'GET /x');
        }
    }

    /**
     * @param array<string, mixed> $document
     * @param class-string<\Throwable> $class
     */
    #[DataProvider('refusalProvider')]
    public function refusesWhatItCannotJudge(array $document, string $class, string $message): void
    {
        Assert::same(Refusal::of(static fn() => Contract::fromArray($document)), [$class, $message]);
    }

    public static function refusalProvider(): iterable
    {
        $item = static fn(array $item, array $extra = []): array => self::document($item, $extra);
        $get = static fn(array $operation, array $extra = []): array => self::document(['get' => $operation + ['responses' => self::OK]], $extra);
        $body = static fn(string $type, array $media): array => self::document(['post' => ['requestBody' => ['content' => [$type => $media]], 'responses' => self::OK]]);
        $query = static fn(array $parameter): array => $get(['parameters' => [['name' => 'q', 'in' => 'querystring'] + $parameter]]);
        $schema = ['schema' => self::FILTER];
        $jsonQuery = ['name' => 'q', 'in' => 'querystring', 'content' => ['application/json' => $schema]];

        yield 'additionalOperations that are a list' => [$item(['additionalOperations' => [['responses' => self::OK]]]), InvalidContract::class, 'OpenAPI additionalOperations of path item "/x" must be an object'];
        yield 'additionalOperations that are a string' => [$item(['additionalOperations' => 'LINK']), InvalidContract::class, 'OpenAPI additionalOperations of path item "/x" must be an object'];
        yield 'an additional operation that is a string' => [$item(['additionalOperations' => ['LINK' => 'x']]), InvalidContract::class, 'Operation at LINK /x must be an object'];
        yield 'a method that is no token' => [$item(['additionalOperations' => ['A B' => []]]), InvalidContract::class, 'OpenAPI additionalOperations of path item "/x" declares an invalid HTTP method "A B"'];
        yield 'a method with a trailing newline' => [$item(['additionalOperations' => ["LINK\n" => []]]), InvalidContract::class, "OpenAPI additionalOperations of path item \"/x\" declares an invalid HTTP method \"LINK\n\""];
        yield 'POST beside its own field' => [$item(['additionalOperations' => ['POST' => []]]), InvalidContract::class, 'OpenAPI additionalOperations of path item "/x" must not declare "POST": the method has the field "post"'];
        yield 'query in any case' => [$item(['additionalOperations' => ['Query' => []]]), InvalidContract::class, 'OpenAPI additionalOperations of path item "/x" must not declare "Query": the method has the field "query"'];
        yield 'an empty map declares nothing' => [$item(['additionalOperations' => []]), InvalidContract::class, 'OpenAPI document declares no operations'];

        foreach (['application/json', self::FORM, 'text/plain', 'multipart/form-data', 'multipart/*', 'text/*', '*/*'] as $type) {
            yield 'itemSchema under ' . $type => [$body($type, ['itemSchema' => []]), UnsupportedSerialization::class, sprintf('OpenAPI itemSchema of media type "%s" of requestBody of operation POST /x is not supported', $type)];
        }
        yield 'a recursive itemSchema under a range' => [
            $get(['responses' => ['200' => ['content' => ['*/*' => ['itemSchema' => ['$ref' => '#/components/schemas/Node']]]]]], ['components' => ['schemas' => ['Node' => ['type' => 'object', 'properties' => ['next' => ['$ref' => '#/components/schemas/Node']]]]]]),
            UnsupportedSerialization::class, 'OpenAPI itemSchema of media type "*/*" of response "200" of operation GET /x is not supported',
        ];
        yield 'an itemSchema that is a list' => [$body('application/jsonl', ['itemSchema' => ['x']]), InvalidContract::class, 'OpenAPI schema of itemSchema of media type "application/jsonl" of requestBody of operation POST /x must be an object'];
        yield 'an itemSchema that does not compile' => [$body('application/jsonl', ['itemSchema' => ['type' => 'string', 'contentSchema' => []]]), UnsupportedSchema::class, 'Unsupported schema keyword "contentSchema": assertion is outside the v0.1 support matrix'];
        foreach (['prefixEncoding' => [[]], 'itemEncoding' => []] as $field => $value) {
            foreach (['Multipart/Form-Data; boundary=x', 'multipart/*', '*/*'] as $type) {
                yield $field . ' under ' . $type => [$body($type, $schema + [$field => $value]), UnsupportedSerialization::class, sprintf('OpenAPI %s of media type "%s" of requestBody of operation POST /x is not supported', $field, $type)];
            }
        }
        foreach (['prefixEncoding' => [[]], 'itemEncoding' => []] as $field => $value) {
            yield $field . ' of a body read by name' => [$body('multipart/mixed', ['schema' => ['type' => 'object'], $field => $value]), UnsupportedSerialization::class, sprintf('OpenAPI %s of media type "multipart/mixed" of requestBody of operation POST /x is not supported', $field)];
            yield 'encoding beside ' . $field => [$body('multipart/mixed', ['encoding' => [], $field => $value]), UnsupportedSerialization::class, 'OpenAPI encoding of media type "multipart/mixed" of requestBody of operation POST /x is not supported'];
        }
        foreach ([['itemSchema' => []], ['schema' => ['type' => 'array']]] as $index => $media) {
            yield 'encoding of a body read by position ' . $index => [$body('multipart/mixed', $media + ['encoding' => ['a' => []]]), UnsupportedSerialization::class, 'OpenAPI encoding of media type "multipart/mixed" of requestBody of operation POST /x is not supported'];
        }
        yield 'a prefixEncoding that is a map' => [$body('multipart/mixed', ['prefixEncoding' => ['a' => []]]), InvalidContract::class, 'OpenAPI prefixEncoding of media type "multipart/mixed" of requestBody of operation POST /x must be a list'];
        yield 'an itemEncoding that is a string' => [$body('multipart/mixed', ['itemEncoding' => 'x']), InvalidContract::class, 'OpenAPI itemEncoding of media type "multipart/mixed" of requestBody of operation POST /x must be an object'];
        yield 'a broken header of a prefixEncoding' => [$body('multipart/mixed', ['prefixEncoding' => [[], ['headers' => ['X-A' => ['required' => 'yes']]]]]), InvalidContract::class, 'OpenAPI required of header "X-A" of prefixEncoding 1 of media type "multipart/mixed" of requestBody of operation POST /x must be a boolean'];
        yield 'a header schema of an itemEncoding that does not compile' => [$body('multipart/mixed', ['itemEncoding' => ['headers' => ['X-A' => ['schema' => ['type' => 'string', 'contentSchema' => []]]]]]), UnsupportedSchema::class, 'Unsupported schema keyword "contentSchema": assertion is outside the v0.1 support matrix'];
        foreach (['encoding', 'prefixEncoding', 'itemEncoding'] as $field) {
            yield $field . ' nested in an itemEncoding' => [$body('multipart/mixed', ['itemEncoding' => [$field => []]]), UnsupportedSerialization::class, sprintf('OpenAPI %s of itemEncoding of media type "multipart/mixed" of requestBody of operation POST /x is not supported', $field)];
            yield $field . ' nested in a prefixEncoding' => [$body('multipart/mixed', ['prefixEncoding' => [[], [$field => []]]]), UnsupportedSerialization::class, sprintf('OpenAPI %s of prefixEncoding 1 of media type "multipart/mixed" of requestBody of operation POST /x is not supported', $field)];
        }
        foreach (['encoding', 'prefixEncoding', 'itemEncoding'] as $field) {
            foreach (['multipart/form-data', self::FORM] as $type) {
                yield 'nested ' . $field . ' under ' . $type => [$body($type, $schema + ['encoding' => ['a' => [$field => []]]]), UnsupportedSerialization::class, sprintf('OpenAPI %s of encoding "a" of media type "%s" of requestBody of operation POST /x is not supported', $field, $type)];
            }
        }

        foreach (['schema' => [], 'style' => 'form', 'explode' => true, 'allowReserved' => false] as $field => $value) {
            yield 'querystring with ' . $field => [$query(['content' => ['application/json' => $schema], $field => $value]), InvalidContract::class, sprintf('Querystring parameter "q" must not declare %s: it is described by content', $field)];
        }
        foreach (['no content' => [], 'an empty content' => ['content' => []], 'a string content' => ['content' => 'x'], 'a list content' => ['content' => [$schema]], 'two media types' => ['content' => ['application/json' => $schema, 'text/plain' => []]]] as $case => $parameter) {
            yield 'querystring with ' . $case => [$query($parameter), InvalidContract::class, 'Querystring parameter "q" must declare content with exactly one media type'];
        }
        foreach (['multipart/form-data', '*/*', 'application/*'] as $type) {
            yield 'querystring of ' . $type => [$query(['content' => [$type => $schema]]), UnsupportedSerialization::class, sprintf('Querystring parameter "q" uses unsupported media type "%s"', $type)];
        }
        yield 'querystring of text with an object schema' => [$query(['content' => ['text/plain' => $schema]]), UnsupportedSerialization::class, 'Querystring parameter "q" of media type "text/plain" requires a string schema'];
        yield 'querystring of a form with a string schema' => [$query(['content' => [self::FORM => ['schema' => ['type' => 'string']]]]), UnsupportedSerialization::class, 'Querystring parameter "q" of media type "application/x-www-form-urlencoded" requires an object schema'];
        yield 'querystring with an encoding style' => [$query(['content' => [self::FORM => $schema + ['encoding' => ['tags' => ['style' => 'pipeDelimited']]]]]), UnsupportedSerialization::class, 'Querystring parameter "q" uses an unsupported encoding style for "tags"'];
        yield 'querystring with a boolean schema' => [$query(['content' => ['application/json' => ['schema' => false]]]), InvalidContract::class, 'OpenAPI parameter schema must be an object'];
        yield 'querystring with a string required' => [$query(['required' => 'yes', 'content' => ['application/json' => $schema]]), InvalidContract::class, 'OpenAPI required of parameter "q" must be a boolean'];
        yield 'querystring with an itemSchema' => [$query(['content' => ['application/jsonl' => ['itemSchema' => []]]]), UnsupportedSerialization::class, 'OpenAPI itemSchema of media type "application/jsonl" of parameter "q" is not supported'];
        yield 'two querystring parameters' => [$get(['parameters' => [$jsonQuery, ['name' => 'r'] + $jsonQuery]]), InvalidContract::class, 'OpenAPI operation GET /x declares more than one querystring parameter'];
        yield 'querystring beside a query parameter of the path item' => [
            $item(['parameters' => [['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']]], 'get' => ['parameters' => [$jsonQuery], 'responses' => self::OK]]),
            InvalidContract::class, 'OpenAPI operation GET /x declares a querystring parameter beside query parameters',
        ];
        yield 'querystring under 3.1' => [['openapi' => '3.1.0'] + $get(['parameters' => [$jsonQuery]]), InvalidContract::class, 'OpenAPI parameter must have a valid name and location'];

        yield 'an unexploded cookie list' => [$get(['parameters' => [['name' => 'c', 'in' => 'cookie', 'style' => 'cookie', 'explode' => false, 'schema' => ['type' => 'array']]]]), UnsupportedSerialization::class, 'Parameter "c" of style "cookie" must not declare explode: false for an array or an object'];
        yield 'style cookie in a query' => [$get(['parameters' => [['name' => 'c', 'in' => 'query', 'style' => 'cookie']]]), UnsupportedSerialization::class, 'Parameter "c" uses unsupported query style "cookie"'];
        yield 'style cookie under 3.1' => [['openapi' => '3.1.0'] + $get(['parameters' => [['name' => 'c', 'in' => 'cookie', 'style' => 'cookie']]]), UnsupportedSerialization::class, 'Parameter "c" uses unsupported cookie style "cookie"'];

        foreach (['a number' => 1, 'null' => null, 'an empty string' => '', 'a fragment' => 'https://e.com/a#b'] as $case => $self) {
            yield '$self that is ' . $case => [$get([], ['$self' => $self]), InvalidContract::class, 'OpenAPI $self must be a URI reference without a fragment'];
        }
        $foreign = ['responses' => ['200' => ['content' => ['application/json' => ['schema' => ['$ref' => 'https://e.com/b#/components/schemas/A']]]]]];
        yield 'a reference to another $self' => [$get($foreign, ['$self' => 'https://e.com/a']), UnsupportedReference::class, 'Only same-document JSON Pointer references are supported, got "https://e.com/b#/components/schemas/A"'];
        yield 'the 3.1 dialect' => [$get([], ['jsonSchemaDialect' => 'https://spec.openapis.org/oas/3.1/dialect/base']), UnsupportedDialect::class, 'Unsupported JSON Schema dialect "https://spec.openapis.org/oas/3.1/dialect/base"'];
        yield 'an unpublished 3.2 dialect' => [$get([], ['jsonSchemaDialect' => 'https://spec.openapis.org/oas/3.2/dialect/2025-01-01']), UnsupportedDialect::class, 'Unsupported JSON Schema dialect "https://spec.openapis.org/oas/3.2/dialect/2025-01-01"'];
        yield 'a repeated path parameter' => [
            ['openapi' => '3.2.0', 'paths' => ['/a/{id}/{id}' => ['get' => ['parameters' => [['name' => 'id', 'in' => 'path', 'required' => true]], 'responses' => self::OK]]]],
            InvalidContract::class, 'Path template "/a/{id}/{id}" names a path parameter more than once',
        ];
        $device = static fn(array $flow): array => ['components' => ['securitySchemes' => ['o' => ['type' => 'oauth2', 'flows' => ['deviceAuthorization' => $flow]]]]];
        yield 'a device flow without its URL' => [$get([], $device(['tokenUrl' => 'https://e.com/t', 'scopes' => []])), InvalidContract::class, 'OpenAPI security scheme "o" must declare a non-empty deviceAuthorizationUrl for flow "deviceAuthorization"'];
        yield 'a device flow under 3.1' => [['openapi' => '3.1.0'] + $get([], $device([])), InvalidContract::class, 'OpenAPI security scheme "o" declares an unsupported flow "deviceAuthorization"'];
    }

    public function ignoresPositionalEncodingWhereTheSpecificationDoes(): void
    {
        $contract = Contract::fromArray(self::document(['post' => ['requestBody' => ['content' => [
            'application/json' => ['schema' => self::FILTER, 'itemEncoding' => [], 'prefixEncoding' => [], 'encoding' => ['a' => ['encoding' => []]]],
            self::FORM => ['schema' => self::FILTER, 'itemEncoding' => []],
        ]], 'responses' => self::OK]]));

        Assert::false($contract->validateRequest($this->request('POST', body: '{"a":"x"}'))->isValid());
    }

    #[DataProvider('queryStringProvider')]
    public function judgesTheWholeQueryString(string $mediaType, array $media, string $query, ?string $code): void
    {
        $contract = Contract::fromArray($this->querystring([$mediaType => $media]));
        $violations = $contract->validateRequest($this->request('GET', '/x?' . $query))->violations;

        Assert::same(array_map(static fn(Violation $violation): string => $violation->code, $violations), $code === null ? [] : [$code]);
        foreach ($violations as $violation) {
            Assert::same([$violation->location, $violation->instancePath], ['querystring', 'q']);
        }
    }

    public static function queryStringProvider(): iterable
    {
        $filter = ['schema' => self::FILTER];
        $text = static fn(string $value): array => ['schema' => ['type' => 'string', 'const' => $value]];
        $schema = 'request.parameter.schema';
        $broken = 'request.parameter.serialization';

        yield 'form' => [self::FORM, $filter, 'a=1&tags=x&tags=y', null];
        yield 'form with parameters and case' => ['Application/X-WWW-Form-Urlencoded; charset=utf-8', $filter, 'a=1', null];
        yield 'form with a wrong member' => [self::FORM, $filter, 'a=x', $schema];
        yield 'form without a required member' => [self::FORM, $filter, 'tags=x', $schema];
        yield 'form with an unknown member' => [self::FORM, $filter, 'a=1&api_key=k', $schema];
        yield 'form with a repeated scalar' => [self::FORM, $filter, 'a=1&a=2', $broken];
        yield 'form reads + as a space' => [self::FORM, ['schema' => ['type' => 'object', 'properties' => ['s' => ['const' => 'a b']]]], 's=a+b', null];
        yield 'form with a JSON member' => [self::FORM, ['schema' => ['type' => 'object', 'properties' => ['f' => self::FILTER]], 'encoding' => ['f' => ['contentType' => 'application/json']]], 'f=%7B%22a%22:1%7D', null];
        yield 'form with a wrong JSON member' => [self::FORM, ['schema' => ['type' => 'object', 'properties' => ['f' => self::FILTER]], 'encoding' => ['f' => ['contentType' => 'application/json']]], 'f=%7B%22a%22:null%7D', $schema];
        yield 'form without a schema' => [self::FORM, [], 'whatever', null];
        yield 'JSON' => ['application/json', $filter, '%7B%22a%22%3A1%7D', null];
        yield 'JSON with a wrong member' => ['application/vnd.filter+json', $filter, '%7B%22a%22%3Anull%7D', $schema];
        yield 'JSON keeps +' => ['application/json', $text('a+b'), '%22a+b%22', null];
        yield 'JSON that is none' => ['application/json', $filter, 'a=1', $broken];
        yield 'JSON that is none, without a schema' => ['application/json', [], 'a=1', $broken];
        yield 'text' => ['application/jsonpath', $text('$.a.b[1:1]'), '%24.a.b%5B1%3A1%5D', null];
        yield 'text keeps +' => ['text/plain', $text('a+b'), 'a+b', null];
        yield 'text that does not match' => ['text/plain', $text('a'), 'b', $schema];
        yield 'text without a schema' => ['text/plain', [], 'a', null];
    }

    public function describesTheQueryStringParameter(): void
    {
        $media = ['schema' => self::FILTER, 'encoding' => ['tags' => ['explode' => true]]];
        $document = $this->querystring([self::FORM => $media], ['required' => true, 'description' => 'filter', 'example' => 'a=1', 'examples' => ['one' => ['dataValue' => ['$ref' => 'data']]]]);
        $contract = Contract::fromArray($document);

        Assert::same($contract->operations()[0]->parameters, [[
            'name' => 'q',
            'in' => 'querystring',
            'required' => true,
            'style' => 'form',
            'explode' => true,
            'allowReserved' => false,
            'schema' => self::FILTER,
            'content' => [self::FORM => $media],
            'description' => 'filter',
            'example' => 'a=1',
            'examples' => ['one' => ['dataValue' => ['$ref' => 'data']]],
            'specPointer' => '/paths/~1x/get/parameters/0',
        ]]);
        $missing = $this->single($contract->validateRequest($this->request('GET')));
        Assert::same([$missing->code, $missing->location, $missing->message], ['request.parameter.missing', 'querystring', 'Required querystring parameter "q" is missing']);
        Assert::same(
            $this->single($contract->validateRequest($this->request('GET', '/x?a=x')))->specPointer,
            '/paths/~1x/get/parameters/0/content/application~1x-www-form-urlencoded/schema',
        );
        Assert::true(Contract::fromArray($this->querystring([self::FORM => $media]))->validateRequest($this->request('GET'))->isValid());
    }

    public function anOperationReplacesTheQueryStringOfItsPathItem(): void
    {
        $parameter = static fn(string $type): array => ['name' => 'q', 'in' => 'querystring', 'content' => ['application/json' => ['schema' => ['type' => $type]]]];
        $contract = Contract::fromArray(self::document(['parameters' => [$parameter('string')], 'get' => ['parameters' => [$parameter('integer')], 'responses' => self::OK]]));

        Assert::true($contract->validateRequest($this->request('GET', '/x?1'))->isValid());
    }

    public function neverPrintsAQueryStringItCouldNotTakeApart(): void
    {
        $formatter = new ValidationResultFormatter();
        $render = fn(string $type, array $media, string $query): string => $formatter->format(
            Contract::fromArray($this->querystring([$type => $media]))->validateRequest($this->request('GET', '/x?' . $query)),
        );

        Assert::string($render('text/plain', ['schema' => ['type' => 'string', 'const' => 'a']], 'api_key=hunter2'))->notContains('hunter2');
        Assert::string($render('application/json', [], 'token=hunter2'))->notContains('hunter2');
        $object = $render(self::FORM, ['schema' => self::FILTER], 'a=wrong&api_key=hunter2');
        Assert::string($object)->notContains('hunter2');
        Assert::string($object)->contains('wrong');
    }

    /** A query string of a form is judged as a form body with the same bytes is. */
    #[Property(runs: 300)]
    public function aFormMeansTheSameInAQueryStringAndInABody(string $form): void
    {
        $media = [self::FORM => ['schema' => self::FILTER]];
        $contract = Contract::fromArray(self::document([
            'get' => ['parameters' => [['name' => 'q', 'in' => 'querystring', 'required' => true, 'content' => $media]], 'responses' => self::OK],
            'post' => ['requestBody' => ['required' => true, 'content' => $media], 'responses' => self::OK],
        ]));
        $query = $contract->validateRequest($this->request('GET', '/x?' . $form));
        $body = $contract->validateRequest(new ServerRequest('POST', '/x', ['Content-Type' => self::FORM], $form));

        Classify::cover(condition: $body->isValid(), label: 'accepted', minPercent: 10.0);
        Classify::cover(condition: !$body->isValid(), label: 'rejected', minPercent: 10.0);
        Assert::same($query->isValid(), $body->isValid());
    }

    /** @return array<string, ArbitraryInterface> */
    public static function aFormMeansTheSameInAQueryStringAndInABodyGenerators(): array
    {
        return ['form' => Gen::map(
            Gen::arrayOf(Gen::frequency([[4, Gen::elements(['a=1', '%61=2'])], [4, Gen::elements(['tags=x', 'tags=a+b', 'tags=%2B'])], [1, Gen::elements(['a=x', 'a=', 'other=1'])]]), 0, 4),
            static fn(array $pairs): string => implode('&', $pairs),
        )];
    }

    /** @return iterable<string, array{string}> */
    public static function aFormMeansTheSameInAQueryStringAndInABodyExamples(): iterable
    {
        yield 'nothing' => [''];
        yield 'a repeated scalar' => ['a=1&a=1'];
        yield 'an encoded name' => ['%61=2'];
    }

    #[DataProvider('cookieProvider')]
    public function aCookieStyleValueIsReadAsItTravels(string $style, array $schema, string $cookie, bool $valid): void
    {
        $contract = Contract::fromArray(self::document(['get' => ['parameters' => [['name' => 'c', 'in' => 'cookie', 'style' => $style, 'schema' => $schema]], 'responses' => self::OK]]));

        Assert::same($contract->validateRequest(new ServerRequest('GET', '/x', ['Cookie' => $cookie]))->isValid(), $valid);
    }

    public static function cookieProvider(): iterable
    {
        $list = ['type' => 'array', 'const' => ['a%20b', 'c']];
        $object = static fn(bool $open): array => ['type' => 'object', 'required' => ['R'], 'properties' => ['R' => ['const' => 'a%20b']], 'additionalProperties' => $open];

        yield 'cookie keeps an escape' => ['cookie', ['type' => 'string', 'const' => 'a%20b'], 'x=1; c=a%20b', true];
        yield 'form decodes it' => ['form', ['type' => 'string', 'const' => 'a b'], 'x=1; c=a%20b', true];
        yield 'cookie does not decode it' => ['cookie', ['type' => 'string', 'const' => 'a b'], 'c=a%20b', false];
        yield 'cookie does not decode a name' => ['cookie', ['type' => 'string', 'const' => 'a'], '%63=b; c=a', true];
        yield 'an exploded list' => ['cookie', $list, 'c=a%20b; c=c', true];
        yield 'a closed object' => ['cookie', $object(false), 'R=a%20b; x=1', true];
        yield 'an escaped name is another name' => ['cookie', $object(false), 'R=a%20b; %52=z', true];
        yield 'form reads the escaped name as the same' => ['form', $object(false), 'R=a%2520b; %52=z', false];
        yield 'an open object' => ['cookie', $object(true), 'R=a%20b; x=1', true];
        yield 'an object that does not match' => ['cookie', $object(false), 'R=a b', false];
    }

    public function anUnexplodedCookieScalarIsAllowed(): void
    {
        $contract = Contract::fromArray(self::document(['get' => ['parameters' => [['name' => 'c', 'in' => 'cookie', 'style' => 'cookie', 'explode' => false, 'schema' => ['type' => 'string']]], 'responses' => self::OK]]));

        Assert::false($contract->operations()[0]->parameters[0]['explode']);
    }

    public function readsAReferenceToTheDocumentsOwnSelf(): void
    {
        $self = 'https://e.com/api/openapi';
        $item = ['get' => ['responses' => ['200' => ['content' => ['application/json' => ['schema' => ['$ref' => $self . '#/components/schemas/Node']]]]]]];
        $schemas = ['components' => ['schemas' => ['Node' => ['type' => 'object', 'properties' => ['next' => ['$ref' => $self . '#/components/schemas/Node'], 'v' => ['type' => 'integer']]]]]];
        $contract = Contract::fromArray(self::document($item, ['$self' => $self] + $schemas));
        $response = static fn(string $body): Response => new Response(200, ['Content-Type' => 'application/json'], $body);

        Assert::true($contract->validateResponse('GET /x', $response('{"next":{"next":{"v":1}}}'))->isValid());
        Assert::false($contract->validateResponse('GET /x', $response('{"next":{"next":{"v":"x"}}}'))->isValid());
        // Under 3.1 `$self` is an unknown field and names nothing.
        Assert::same(Refusal::of(fn() => Contract::fromArray(self::document($item, ['$self' => $self] + $schemas, version: '3.1.0')))[0], UnsupportedReference::class);
    }

    public function acceptsThePublishedDialects(): void
    {
        foreach (['https://json-schema.org/draft/2020-12/schema', 'https://spec.openapis.org/oas/3.2/dialect/2025-09-17', 'https://spec.openapis.org/oas/3.2/dialect/2026-02-26'] as $uri) {
            $contract = Contract::fromArray(self::document(['post' => ['requestBody' => $this->json(['$schema' => $uri] + self::FILTER), 'responses' => self::OK]], ['jsonSchemaDialect' => $uri]));

            Assert::false($contract->validateRequest($this->request('POST', body: '{"a":"x"}'))->isValid());
        }
        [, $message] = Refusal::of(fn() => Contract::fromArray(self::document(['post' => ['requestBody' => $this->json(['type' => 'string', 'nullable' => true]), 'responses' => self::OK]])));
        Assert::string($message)->contains('use a type union containing null in OAS 3.2');
    }

    public function readsAMediaTypeReachedThroughAReference(): void
    {
        $contract = Contract::fromArray(self::document(
            ['post' => ['requestBody' => ['content' => ['application/json' => ['$ref' => '#/components/mediaTypes/Filter']]], 'responses' => self::OK]],
            ['components' => ['mediaTypes' => ['Filter' => ['schema' => self::FILTER]]]],
        ));

        Assert::true($contract->validateRequest($this->request('POST', body: '{"a":1}'))->isValid());
        Assert::false($contract->validateRequest($this->request('POST', body: '{"a":"x"}'))->isValid());
    }

    public function compilesSecuritySchemesOfTheNewVersion(): void
    {
        $contract = Contract::fromArray(self::document(['get' => ['responses' => self::OK]], ['components' => ['securitySchemes' => [
            'mtls' => ['type' => 'mutualTLS', 'deprecated' => true],
            'device' => ['type' => 'oauth2', 'oauth2MetadataUrl' => 'https://e.com/m', 'flows' => ['deviceAuthorization' => ['deviceAuthorizationUrl' => 'https://e.com/d', 'tokenUrl' => 'https://e.com/t', 'scopes' => ['read' => 'Read']]]],
        ]]]));

        Assert::same($contract->securitySchemes(), [
            'mtls' => ['type' => 'mutualTLS'],
            'device' => ['type' => 'oauth2', 'flows' => ['deviceAuthorization' => ['scopes' => ['read' => 'Read'], 'deviceAuthorizationUrl' => 'https://e.com/d', 'tokenUrl' => 'https://e.com/t']]],
        ]);
    }

    /** @param list<string> $expected */
    #[DataProvider('discriminatorProvider')]
    public function followsTheDefaultBranchOfADiscriminator(array $discriminator, string $body, array $expected, string $version = '3.2.0'): void
    {
        $contract = Contract::fromArray(self::document(['post' => ['requestBody' => $this->json([
            'oneOf' => [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Other']],
            'discriminator' => ['propertyName' => 'kind'] + $discriminator,
        ]), 'responses' => self::OK]], ['components' => ['schemas' => [
            'Cat' => ['type' => 'object', 'required' => ['kind', 'lives'], 'properties' => ['kind' => ['const' => 'cat'], 'lives' => ['type' => 'integer']]],
            'Other' => ['type' => 'object', 'required' => ['name'], 'properties' => ['kind' => ['not' => ['const' => 'cat']], 'name' => ['type' => 'string']]],
        ]]], version: $version));
        $violations = $contract->validateRequest($this->request('POST', body: $body))->violations;

        Assert::same(array_map(static fn(Violation $violation): string => $violation->instancePath . ' ' . $violation->keyword, $violations), $expected);
    }

    public static function discriminatorProvider(): iterable
    {
        $default = ['mapping' => ['cat' => 'Cat'], 'defaultMapping' => 'Other'];

        yield 'a mapped value keeps its branch' => [$default, '{"kind":"cat","lives":"x"}', ['$.lives type']];
        yield 'an unknown value takes the default' => [$default, '{"kind":"dog","name":1}', ['$.name type']];
        yield 'an absent value takes the default' => [$default, '{"name":1}', ['$.name type']];
        yield 'a value that is no string takes the default' => [$default, '{"kind":1,"name":1}', ['$.name type']];
        yield 'the default by reference' => [['defaultMapping' => '#/components/schemas/Other'], '{"name":1}', ['$.name type']];
        yield 'a default that names no branch, value unknown' => [['defaultMapping' => 'Nobody'], '{"kind":"dog","name":1}', ['$.kind discriminator']];
        yield 'a default that names no branch, value absent' => [['defaultMapping' => 'Nobody'], '{"name":1}', ['$.kind required', '$.lives required', '$.name type']];
        yield 'no default, value unknown' => [[], '{"kind":"dog","name":1}', ['$.kind discriminator']];
        yield 'an unknown value under 3.1' => [$default, '{"kind":"dog","name":1}', ['$.kind discriminator'], '3.1.0'];
        yield 'an absent value under 3.1' => [$default, '{"name":1}', ['$.kind required', '$.lives required', '$.name type'], '3.1.0'];
        yield 'a valid value of the default' => [$default, '{"kind":"dog","name":"x"}', []];
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function document(array $item, array $extra = [], string $version = '3.2.0'): array
    {
        return ['openapi' => $version, 'info' => ['title' => 't', 'version' => '1'], 'paths' => ['/x' => $item]] + $extra;
    }

    /**
     * @param array<string, mixed> $content
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function querystring(array $content, array $extra = []): array
    {
        return self::document(['get' => ['parameters' => [['name' => 'q', 'in' => 'querystring', 'content' => $content] + $extra], 'responses' => self::OK]]);
    }

    /** @return array<string, mixed> */
    private function json(array $schema): array
    {
        return ['content' => ['application/json' => ['schema' => $schema]]];
    }

    private function request(string $method, string $target = '/x', ?string $body = null): ServerRequest
    {
        return new ServerRequest($method, $target, $body === null ? [] : ['Content-Type' => 'application/json'], $body);
    }

    private function single(ValidationResult $result): Violation
    {
        Assert::same(count($result->violations), 1);

        return $result->violations[0];
    }
}
