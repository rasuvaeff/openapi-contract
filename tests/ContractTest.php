<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Tests;

use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Rasuvaeff\OpenApiContract\Contract;
use Rasuvaeff\OpenApiContract\ContractException;
use Rasuvaeff\OpenApiContract\ContractViolation;
use Rasuvaeff\OpenApiContract\Internal\Compilation\CompiledDocument;
use Rasuvaeff\OpenApiContract\Internal\Compilation\DeclaredShape;
use Rasuvaeff\OpenApiContract\Internal\Compilation\DocumentCompiler;
use Rasuvaeff\OpenApiContract\Internal\Compilation\DocumentNodes;
use Rasuvaeff\OpenApiContract\Internal\Compilation\MessageCompiler;
use Rasuvaeff\OpenApiContract\Internal\Compilation\OperationCompiler;
use Rasuvaeff\OpenApiContract\Internal\Compilation\OperationSchemas;
use Rasuvaeff\OpenApiContract\Internal\Compilation\ParameterCompiler;
use Rasuvaeff\OpenApiContract\Internal\Compilation\SchemaShape;
use Rasuvaeff\OpenApiContract\Internal\Compilation\SecurityRequirementCompiler;
use Rasuvaeff\OpenApiContract\Internal\Compilation\ServerCompiler;
use Rasuvaeff\OpenApiContract\Internal\Exception\UnsupportedDialect;
use Rasuvaeff\OpenApiContract\Internal\Reference\JsonPointerResolver;
use Rasuvaeff\OpenApiContract\InvalidContract;
use Rasuvaeff\OpenApiContract\Limits;
use Rasuvaeff\OpenApiContract\MatchedOperation;
use Rasuvaeff\OpenApiContract\Operation;
use Rasuvaeff\OpenApiContract\UnknownOperation;
use Rasuvaeff\OpenApiContract\UnsupportedSerialization;
use Rasuvaeff\OpenApiContract\UnsupportedVersion;
use Rasuvaeff\OpenApiContract\ValidationResultFormatter;
use Rasuvaeff\OpenApiContract\Violation;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(Contract::class)]
#[Covers(CompiledDocument::class)]
#[Covers(DocumentCompiler::class)]
#[Covers(DeclaredShape::class)]
#[Covers(MessageCompiler::class)]
#[Covers(OperationCompiler::class)]
#[Covers(ParameterCompiler::class)]
#[Covers(SchemaShape::class)]
#[Covers(SecurityRequirementCompiler::class)]
#[Covers(ServerCompiler::class)]
#[Covers(DocumentNodes::class)]
#[Covers(OperationSchemas::class)]
#[Covers(JsonPointerResolver::class)]
#[Covers(InvalidContract::class)]
#[Covers(UnknownOperation::class)]
#[Covers(UnsupportedSerialization::class)]
#[Covers(UnsupportedVersion::class)]
#[Covers(ContractException::class)]
#[Covers(UnsupportedDialect::class)]
final class ContractTest
{
    public function matchesConcretePathBeforeTemplate(): void
    {
        $contract = Contract::fromArray([
            'openapi' => '3.1.0',
            'paths' => [
                '/pets/{id}' => [
                    'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true]],
                    'get' => ['operationId' => 'byId', 'responses' => ['200' => []]],
                ],
                '/pets/mine' => ['get' => ['operationId' => 'mine', 'responses' => ['200' => []]]],
            ],
        ]);

        $matched = $contract->requireMatch(new ServerRequest('GET', '/pets/mine'));

        Assert::same($matched->operation->operationId, 'mine');
        Assert::same($matched->pathParameters, []);
    }

    public function validatesPatternPropertiesAndPropertyNamesInContracts(): void
    {
        $contract = Contract::fromArray([
            'openapi' => '3.1.0',
            'paths' => ['/labels' => ['get' => ['responses' => [
                '200' => ['content' => ['application/json' => ['schema' => [
                    'type' => 'object',
                    'patternProperties' => ['^x-' => ['type' => 'integer', 'minimum' => 1]],
                    'propertyNames' => ['pattern' => '^x-[a-z]+$'],
                    'additionalProperties' => false,
                ]]]],
            ]]]],
        ]);
        $response = static fn(string $body): Response => new Response(200, ['Content-Type' => 'application/json'], $body);

        Assert::true($contract->validateResponse('GET /labels', $response('{"x-count":2}'))->isValid());
        Assert::false($contract->validateResponse('GET /labels', $response('{"x-count":0}'))->isValid());
        Assert::false($contract->validateResponse('GET /labels', $response('{"count":2}'))->isValid());
    }

    public function decodesPathParameterExactlyOnce(): void
    {
        $contract = Contract::fromArray([
            'openapi' => '3.0.3',
            'paths' => ['/pets/{id}' => [
                'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true]],
                'get' => ['operationId' => 'byId', 'responses' => ['200' => []]],
            ]],
        ]);

        $matched = $contract->requireMatch(new ServerRequest('GET', '/pets/a%20b'));

        Assert::same($matched->pathParameters, ['id' => 'a%20b']);
        Assert::null($contract->match(new ServerRequest('POST', '/pets/a%20b')));
    }

    public function supportsServerBasePathAndOperationFallbackIdentity(): void
    {
        $contract = Contract::fromArray([
            'openapi' => '3.1.0',
            'servers' => [['url' => 'https://api.example.test/v1']],
            'paths' => ['/health' => ['get' => ['responses' => ['200' => []]]]],
        ]);

        $matched = $contract->requireMatch(new ServerRequest('GET', '/v1/health'));

        Assert::same($matched->operation->key, 'GET /health');
        Assert::null($matched->operation->operationId);
    }

    public function rejectsUnsupportedVersion(): void
    {
        Expect::exception(UnsupportedVersion::class);

        Contract::fromArray(['openapi' => '3.3.0', 'paths' => ['/x' => []]]);
    }

    public function rejectsVersionWithTrailingData(): void
    {
        Expect::exception(UnsupportedVersion::class);

        Contract::fromArray(['openapi' => '3.1.0-beta', 'paths' => ['/x' => []]]);
    }

    public function rejectsVersionWithLeadingData(): void
    {
        Expect::exception(UnsupportedVersion::class);

        Contract::fromArray(['openapi' => 'v3.1.0', 'paths' => ['/x' => []]]);
    }

    public function rejectsDuplicateOperationId(): void
    {
        Expect::exception(InvalidContract::class);

        Contract::fromArray([
            'openapi' => '3.0.0',
            'paths' => [
                '/a' => ['get' => ['operationId' => 'same', 'responses' => ['200' => []]]],
                '/b' => ['post' => ['operationId' => 'same', 'responses' => ['200' => []]]],
            ],
        ]);
    }

    public function rejectsAmbiguousTemplates(): void
    {
        Expect::exception(InvalidContract::class);

        Contract::fromArray([
            'openapi' => '3.1.0',
            'paths' => [
                '/pets/{id}' => [
                    'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true]],
                    'get' => ['responses' => ['200' => []]],
                ],
                '/pets/{name}' => [
                    'parameters' => [['name' => 'name', 'in' => 'path', 'required' => true]],
                    'get' => ['responses' => ['200' => []]],
                ],
            ],
        ]);
    }

    public function resolvesPathItemReferences(): void
    {
        $contract = Contract::fromArray([
            'openapi' => '3.1.0',
            'components' => ['pathItems' => [
                'pet' => ['get' => ['operationId' => 'pet.get', 'responses' => ['200' => []]]],
            ]],
            'paths' => ['/pet' => ['$ref' => '#/components/pathItems/pet']],
        ]);

        Assert::same($contract->requireMatch(new ServerRequest('GET', '/pet'))->operation->operationId, 'pet.get');
    }

    public function rejectsMalformedPathEntries(): void
    {
        Expect::exception(InvalidContract::class);
        Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/broken' => 'not-an-object']]);
    }

    /**
     * A percent-encoded separator is part of the segment, not a boundary:
     * the path is split on the raw `/`, and each segment is decoded on its
     * own. `/pets/a%2Fb` used to be "no operation matches" for a request
     * the document declares — and whose parameter the application receives
     * as `a/b`.
     */
    #[DataProvider('encodedSeparatorProvider')]
    public function anEncodedSeparatorStaysInsideItsSegment(string $path, ?string $operationId, array $pathParameters): void
    {
        $contract = Contract::fromArray([
            'openapi' => '3.1.0',
            'paths' => [
                '/pets/{name}' => [
                    'parameters' => [['name' => 'name', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'pattern' => '^[a-z]+[/\\\\][a-z]+$']]],
                    'get' => ['operationId' => 'pets.byName', 'responses' => ['200' => []]],
                ],
                '/pets/a%2Fb' => ['get' => ['operationId' => 'pets.literal', 'responses' => ['200' => []]]],
                '/pets/a/b' => ['get' => ['operationId' => 'pets.nested', 'responses' => ['200' => []]]],
            ],
        ]);

        $matched = $contract->match(new ServerRequest('GET', $path));
        if ($operationId === null) {
            Assert::null($matched);

            return;
        }
        Assert::instanceOf($matched, MatchedOperation::class);
        Assert::same($matched->operation->key, $operationId);
        Assert::same($matched->pathParameters, $pathParameters);
        // The captured value is decoded once, on the way to its schema.
        Assert::true($contract->validateRequest(new ServerRequest('GET', $path))->isValid());
    }

    /** @return iterable<string, array{string, ?string, array<string, string>}> */
    public static function encodedSeparatorProvider(): iterable
    {
        yield 'an encoded slash is captured by the placeholder' => ['/pets/a%2Fb', 'pets.byName', ['name' => 'a%2Fb']];
        yield 'an encoded backslash is captured by the placeholder' => ['/pets/a%5Cb', 'pets.byName', ['name' => 'a%5Cb']];
        yield 'a lowercase escape is the same separator' => ['/pets/a%2fb', 'pets.byName', ['name' => 'a%2fb']];
        yield 'a raw slash is a segment boundary and selects the concrete path' => ['/pets/a/b', 'pets.nested', []];
        yield 'a literal segment is matched as written, so an encoded one is the template' => ['/pets/a%252Fb', 'pets.literal', []];
        yield 'an encoded slash does not make a segment out of two' => ['/pets%2Fa/b', null, []];
    }

    public function rejectsUnsupportedParameterStyle(): void
    {
        Expect::exception(UnsupportedSerialization::class);

        Contract::fromArray([
            'openapi' => '3.1.0',
            'paths' => ['/pets' => ['get' => [
                'parameters' => [['name' => 'filter', 'in' => 'query', 'style' => 'matrix']],
                'responses' => ['200' => []],
            ]]],
        ]);
    }

    public function requireMatchReportsUnknownOperation(): void
    {
        Expect::exception(UnknownOperation::class);

        Contract::fromArray([
            'openapi' => '3.0.0',
            'paths' => ['/x' => ['get' => ['responses' => ['200' => []]]]],
        ])
            ->requireMatch(new ServerRequest('GET', '/missing'));
    }

    /**
     * The exception message lands in the same logs as a violation message,
     * and a query string or userinfo is where a credential travels. The
     * unmatched *violation* has printed the path alone for that reason; the
     * exception printed the whole URI.
     */
    public function requireMatchPrintsThePathAndNotTheUri(): void
    {
        $contract = Contract::fromArray([
            'openapi' => '3.1.0',
            'paths' => ['/x' => ['get' => ['responses' => ['200' => []]]]],
        ]);

        try {
            $contract->requireMatch(new Request('post', 'https://user:PASSW0RD@api.example.com/missing?api_key=SECRET'));
        } catch (UnknownOperation $exception) {
            Assert::same($exception->getMessage(), 'No operation matches POST /missing');

            return;
        }

        Assert::true(actual: false, message: 'Expected UnknownOperation');
    }

    public function rejectsEmptyResponsesObject(): void
    {
        Expect::exception(InvalidContract::class);

        Contract::fromArray([
            'openapi' => '3.1.0',
            'paths' => ['/x' => ['get' => ['responses' => []]]],
        ]);
    }

    public function inheritsAndOverridesSecurityRequirements(): void
    {
        $contract = Contract::fromArray([
            'openapi' => '3.1.0',
            'components' => ['securitySchemes' => [
                'oauth' => ['type' => 'oauth2', 'flows' => ['implicit' => ['authorizationUrl' => 'https://id.example.test/auth', 'scopes' => ['read' => 'Read']]]],
                'apiKey' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Api-Key'],
            ]],
            'security' => [['oauth' => ['read']]],
            'paths' => [
                '/secure' => ['get' => ['operationId' => 'secure', 'responses' => ['200' => []]]],
                '/public' => ['get' => ['operationId' => 'public', 'security' => [], 'responses' => ['200' => []]]],
            ],
        ]);

        Assert::same($contract->operation('secure')->security, [['oauth' => ['read']]]);
        Assert::same($contract->operation('public')->security, []);
    }

    public function rejectsUnknownSecuritySchemeReferences(): void
    {
        Expect::exception(InvalidContract::class);

        Contract::fromArray([
            'openapi' => '3.1.0',
            'security' => [['missing' => []]],
            'paths' => ['/x' => ['get' => ['responses' => ['200' => []]]]],
        ]);
    }

    public function rejectsMalformedSecurityRequirement(): void
    {
        Expect::exception(InvalidContract::class);

        Contract::fromArray([
            'openapi' => '3.1.0',
            'components' => ['securitySchemes' => ['apiKey' => ['type' => 'apiKey', 'name' => 'k', 'in' => 'query']]],
            'security' => [['apiKey' => 'read']],
            'paths' => ['/x' => ['get' => ['responses' => ['200' => []]]]],
        ]);
    }

    public function rejectsNullSecurityFields(): void
    {
        Expect::exception(InvalidContract::class);

        Contract::fromArray([
            'openapi' => '3.1.0',
            'security' => null,
            'paths' => ['/x' => ['get' => ['responses' => ['200' => []]]]],
        ]);
    }

    public function rejectsNullSecuritySchemes(): void
    {
        Expect::exception(InvalidContract::class);

        Contract::fromArray([
            'openapi' => '3.1.0',
            'components' => ['securitySchemes' => null],
            'paths' => ['/x' => ['get' => ['responses' => ['200' => []]]]],
        ]);
    }

    public function rejectsMissingAndEmptyPaths(): void
    {
        Expect::exception(InvalidContract::class);

        Contract::fromArray(['openapi' => '3.1.0', 'paths' => []]);
    }

    public function rejectsInvalidPathAndOperationShapes(): void
    {
        Expect::exception(InvalidContract::class);

        Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['health' => []]]);
    }

    public function rejectsNonObjectOperation(): void
    {
        Expect::exception(InvalidContract::class);

        Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/health' => ['get' => 'invalid']]]);
    }

    public function rejectsInvalidOperationId(): void
    {
        Expect::exception(InvalidContract::class);

        Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/health' => ['get' => ['operationId' => 42, 'responses' => ['200' => []]]]]]);
    }

    public function rejectsInvalidServerDefinitions(): void
    {
        Expect::exception(InvalidContract::class);

        Contract::fromArray(['openapi' => '3.1.0', 'servers' => [['url' => 42]], 'paths' => ['/health' => ['get' => ['responses' => ['200' => []]]]]]);
    }

    public function rejectsInvalidComponentsAndSchemes(): void
    {
        Expect::exception(InvalidContract::class);

        Contract::fromArray(['openapi' => '3.1.0', 'components' => ['securitySchemes' => ['api']], 'paths' => ['/health' => ['get' => ['responses' => ['200' => []]]]]]);
    }

    public function rejectsMalformedResponseDefinitions(): void
    {
        Expect::exception(InvalidContract::class);

        Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/health' => ['get' => ['responses' => ['200' => 'invalid']]]]]);
    }

    public function rejectsMalformedParametersAndSchemas(): void
    {
        Expect::exception(InvalidContract::class);

        Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/health' => ['get' => [
            'parameters' => [['name' => '', 'in' => 'query', 'schema' => ['type' => 'string']]],
            'responses' => ['200' => []],
        ]]]]);
    }

    public function rejectsParameterContentSerialization(): void
    {
        Expect::exception(UnsupportedSerialization::class);

        Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/health' => ['get' => [
            'parameters' => [['name' => 'filter', 'in' => 'query', 'content' => ['application/json' => []]]],
            'responses' => ['200' => []],
        ]]]]);
    }

    public function rejectsUnsupportedJsonSchemaDialect(): void
    {
        Expect::exception(UnsupportedDialect::class);

        Contract::fromArray(['openapi' => '3.1.0', 'jsonSchemaDialect' => 'https://example.test/dialect', 'paths' => ['/health' => ['get' => ['responses' => ['200' => []]]]]]);
    }

    public function loadsJsonAndRejectsNonObjectDocuments(): void
    {
        $contract = Contract::fromJson('{"openapi":"3.1.0","paths":{"/health":{"get":{"responses":{"200":{}}}}}}');
        Assert::same($contract->operations()[0]->method, 'GET');

        Expect::exception(InvalidContract::class);
        Contract::fromJson('[]');
    }

    public function rejectsInvalidJsonDocument(): void
    {
        Expect::exception(InvalidContract::class);

        Contract::fromJson('{broken');
    }

    public function loadsJsonFromFileAndRejectsUnreadableFile(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'openapi-');
        if ($path === false) {
            throw new \RuntimeException('Unable to allocate temporary file');
        }
        file_put_contents($path, '{"openapi":"3.1.0","paths":{"/health":{"get":{"responses":{"200":{}}}}}}');

        try {
            Assert::same(Contract::fromFile($path)->operations()[0]->path, '/health');
        } finally {
            unlink($path);
        }

        Expect::exception(InvalidContract::class);
        Contract::fromFile('/path/that/does/not/exist.json');
    }

    public function reportsTheRejectedVersionInTheMessage(): void
    {
        try {
            Contract::fromArray(['openapi' => '2.0.0', 'paths' => ['/x' => []]]);
            Assert::true(actual: false);
        } catch (UnsupportedVersion $exception) {
            Assert::same($exception->getMessage(), 'Unsupported OpenAPI version "2.0.0"; supported versions are 3.0.x, 3.1.x and 3.2.x');
        }

        try {
            Contract::fromArray(['openapi' => 42, 'paths' => ['/x' => []]]);
            Assert::true(actual: false);
        } catch (UnsupportedVersion $exception) {
            Assert::same($exception->getMessage(), 'Unsupported OpenAPI version "missing"; supported versions are 3.0.x, 3.1.x and 3.2.x');
        }
    }

    public function appliesTheDialectGateToTheDetectedVersion(): void
    {
        $document = [
            'openapi' => '3.1.0',
            'jsonSchemaDialect' => 'https://json-schema.org/draft/2020-12/schema',
            'paths' => ['/h' => ['get' => ['responses' => ['200' => []]]]],
        ];
        Assert::same(Contract::fromArray($document)->operations()[0]->method, 'GET');

        Expect::exception(UnsupportedDialect::class);
        $document['openapi'] = '3.0.3';
        Contract::fromArray($document);
    }

    public function rejectsANonArrayPathsValue(): void
    {
        Expect::exception(InvalidContract::class);

        Contract::fromArray(['openapi' => '3.1.0', 'paths' => 'invalid']);
    }

    public function reportsExactMessagesForMalformedOperations(): void
    {
        try {
            Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/x' => ['get' => 'invalid']]]);
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'Operation at GET /x must be an object');
        }

        try {
            Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/x' => ['get' => ['operationId' => 42, 'responses' => ['200' => []]]]]]);
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'Operation at GET /x has an invalid operationId');
        }
    }

    public function allowsTheSameTemplateShapeOnDifferentMethods(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => [
            '/pets/{id}' => [
                'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true]],
                'get' => ['responses' => ['200' => []]],
            ],
            '/pets/{petId}' => [
                'parameters' => [['name' => 'petId', 'in' => 'path', 'required' => true]],
                'post' => ['responses' => ['200' => []]],
            ],
        ]]);

        Assert::same(count($contract->operations()), 2);
    }

    public function reportsTheAmbiguousPathsWithTheUppercaseMethod(): void
    {
        try {
            Contract::fromArray(['openapi' => '3.1.0', 'paths' => [
                '/pets/{id}' => [
                    'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true]],
                    'get' => ['responses' => ['200' => []]],
                ],
                '/pets/{name}' => [
                    'parameters' => [['name' => 'name', 'in' => 'path', 'required' => true]],
                    'get' => ['responses' => ['200' => []]],
                ],
            ]]);
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'Ambiguous OpenAPI paths "/pets/{id}" and "/pets/{name}" for method GET');
        }
    }

    /**
     * A tree, a thread, a nested error: a schema whose member is the schema
     * itself. It used to be refused as a chain too deep; it compiles to a
     * `$defs` member the back-reference points to, and the backend follows
     * the reference — so the leaf three levels down is judged, in the
     * direction the message is read in.
     */
    public function validatesARecursiveSchemaAtEveryDepth(): void
    {
        $contract = Contract::fromArray($this->treeDocument('3.1.0'));
        $request = static fn(string $body): ServerRequest => new ServerRequest('POST', '/tree', ['Content-Type' => 'application/json'], $body);
        $response = static fn(string $body): Response => new Response(200, ['Content-Type' => 'application/json'], $body);

        $valid = '{"name":"a","children":[{"name":"b","children":[{"name":"c","children":[{"name":"d"}]}]}]}';
        Assert::true($contract->validateRequest($request($valid))->isValid());
        // The four older leaf rungs — the two genuine failures here, and the
        // backend's spurious `additionalProperties` at each closed ancestor
        // whose declared member carried the failure (#175) — are now two.
        Assert::same(
            array_map(static fn(Violation $v): string => $v->code, $contract->validateRequest($request('{"name":"a","children":[{"name":"b","children":[{"nam":"c"}]}]}'))->violations),
            ['request.body.schema', 'request.body.schema'],
        );
        // `id` is readOnly: never demanded on a request, at any depth, and
        // demanded at every depth of a response.
        Assert::true($contract->validateRequest($request('{"name":"a","children":[{"name":"b","id":1}]}'))->isValid());
        Assert::same(
            array_map(static fn(Violation $v): string => $v->code, $contract->validateResponse('tree.create', $response($valid))->violations),
            ['response.body.schema', 'response.body.schema', 'response.body.schema', 'response.body.schema'],
        );
        Assert::true($contract->validateResponse('tree.create', $response('{"id":1,"name":"a","children":[{"id":2,"name":"b","children":[{"id":3,"name":"c"}]}]}'))->isValid());

        $schema = $contract->operation('tree.create')->requestBody['content']['application/json']['schema'];
        Assert::same(array_keys($schema['$defs']), ['components.schemas.Node']);
        Assert::same($schema['properties']['children']['items'], ['$ref' => '#/$defs/components.schemas.Node', 'type' => 'object']);
    }

    /**
     * Under 3.0 the same tree spells nullability as a keyword, and the
     * `$defs` member is normalized by the dialect like every other schema.
     */
    public function validatesARecursiveSchemaUnderOpenApi30(): void
    {
        $contract = Contract::fromArray($this->treeDocument('3.0.3'));
        $request = static fn(string $body): ServerRequest => new ServerRequest('POST', '/tree', ['Content-Type' => 'application/json'], $body);

        Assert::true($contract->validateRequest($request('{"name":"a","children":[{"name":"b","note":null,"children":[{"name":"c","note":null}]}]}'))->isValid());
        Assert::false($contract->validateRequest($request('{"name":"a","children":[{"name":"b","children":[{"name":"c","note":5}]}]}'))->isValid());
    }

    /**
     * `{}` is the schema with no keywords and admits everything; it decodes
     * to the empty array, which used to be refused as a list where a schema
     * was expected — GitHub's REST description declares `items: {}` — and,
     * once accepted, has to go back on the wire as `{}`, because `[]` is not
     * a schema to the backend. A 3.0 `{nullable: true}` normalizes down to
     * the same empty schema.
     */
    public function acceptsAnEmptySubschemaWhereverASchemaMayStand(): void
    {
        $document = ['openapi' => '3.0.3', 'paths' => ['/h' => ['post' => [
            'operationId' => 'h',
            'requestBody' => ['content' => ['application/json' => ['schema' => [
                'type' => 'object',
                'properties' => [
                    'anything' => ['type' => 'array', 'items' => []],
                    'parent' => ['nullable' => true],
                    'open' => [],
                ],
                'additionalProperties' => [],
            ]]]],
            'responses' => ['204' => ['description' => 'ok']],
        ]]]];
        $contract = Contract::fromArray($document);
        $request = static fn(string $body): ServerRequest => new ServerRequest('POST', '/h', ['Content-Type' => 'application/json'], $body);

        Assert::true($contract->validateRequest($request('{"anything":[1,"x",null,{}],"parent":null,"open":[],"extra":{"a":1}}'))->isValid());
        Assert::false($contract->validateRequest($request('{"anything":"not a list"}'))->isValid());
    }

    /**
     * A component reached twice below the decoder horizon compiles to one
     * `$defs` member the further uses reference — the shared-component DAG
     * Stripe's spec3.json is made of, which inlining expanded past twenty
     * million nodes for one schema (#161). The verdict does not move: the
     * backend follows the reference into the def, in the direction the
     * message is read in — the `readOnly` `code` is never demanded on a
     * request and always demanded on a response, inside the def as outside
     * it.
     */
    public function validatesASharedComponentDeferredToDefs(): void
    {
        $contract = Contract::fromArray([
            'openapi' => '3.1.0',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => ['/parcels' => ['post' => [
                'operationId' => 'parcels.create',
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Parcel']]]],
                'responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Parcel']]]]],
            ]]],
            'components' => ['schemas' => [
                'Address' => [
                    'type' => 'object',
                    'required' => ['city', 'zip', 'code'],
                    'additionalProperties' => false,
                    'properties' => [
                        'city' => ['type' => 'string'],
                        'zip' => ['type' => 'string'],
                        'code' => ['type' => 'integer', 'readOnly' => true],
                    ],
                ],
                'Parcel' => ['type' => 'object', 'required' => ['sendTo'], 'properties' => [
                    'sendTo' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Address']],
                    'billTo' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Address']],
                ]],
            ]],
        ]);
        $request = static fn(string $body): ServerRequest => new ServerRequest('POST', '/parcels', ['Content-Type' => 'application/json'], $body);
        $response = static fn(string $body): Response => new Response(200, ['Content-Type' => 'application/json'], $body);
        $address = static fn(array $overrides): string => json_encode(['city' => 'x', 'zip' => '1', 'code' => 7, ...$overrides], JSON_THROW_ON_ERROR);
        $noCode = json_encode(['city' => 'x', 'zip' => '1'], JSON_THROW_ON_ERROR);

        $schema = $contract->operation('parcels.create')->requestBody['content']['application/json']['schema'];
        Assert::same(array_keys($schema['$defs']), ['components.schemas.Address']);
        Assert::same(
            $schema['properties']['billTo']['items'],
            ['$ref' => '#/$defs/components.schemas.Address', 'type' => 'object'],
        );
        Assert::false(array_key_exists('$ref', $schema['properties']['sendTo']['items']));

        Assert::true($contract->validateRequest($request(sprintf('{"sendTo":[%s],"billTo":[%s]}', $address([]), $address([]))))->isValid());
        Assert::true($contract->validateRequest($request(sprintf('{"sendTo":[%s],"billTo":[%s]}', $noCode, $address([]))))->isValid());
        Assert::same(
            array_map(static fn(Violation $v): string => $v->code, $contract->validateRequest($request(sprintf('{"sendTo":[%s],"billTo":[%s]}', $address([]), $address(['city' => 5]))))->violations),
            ['request.body.schema'],
        );
        Assert::true($contract->validateResponse('parcels.create', $response(sprintf('{"sendTo":[%s],"billTo":[%s],"code":1}', $address([]), $address([]))))->isValid());
        Assert::same(
            array_map(static fn(Violation $v): string => $v->code, $contract->validateResponse('parcels.create', $response(sprintf('{"sendTo":[%s],"code":1}', $noCode)))->violations),
            ['response.body.schema'],
        );
    }

    /**
     * A form body reads its parts off the property schemas, two levels below
     * the root — the level the shared-component rule keeps inlined — and the
     * `items` of a list property one level below that is deferred and read
     * for nothing but its carried `type`. The parts decode and are judged
     * exactly as they were before the rule existed.
     */
    public function decodesAFormBodyAroundADeferredItemsComponent(): void
    {
        $contract = Contract::fromArray([
            'openapi' => '3.1.0',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => ['/f' => ['post' => [
                'operationId' => 'f.create',
                'requestBody' => ['required' => true, 'content' => ['application/x-www-form-urlencoded' => ['schema' => [
                    'type' => 'object',
                    'properties' => [
                        'good' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Count']],
                        'also' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Count']],
                    ],
                ]]]],
                'responses' => ['204' => ['description' => 'ok']],
            ]]],
            'components' => ['schemas' => ['Count' => ['type' => 'integer', 'minimum' => 1]]],
        ]);
        $request = static fn(string $body): ServerRequest => new ServerRequest('POST', '/f', ['Content-Type' => 'application/x-www-form-urlencoded'], $body);

        Assert::true($contract->validateRequest($request('good=1&good=2&also=3'))->isValid());
        Assert::same(
            array_map(static fn(Violation $v): string => $v->code, $contract->validateRequest($request('good=1&also=0'))->violations),
            ['request.body.schema'],
        );
        Assert::same(
            array_map(static fn(Violation $v): string => $v->code, $contract->validateRequest($request('good=x&also=2'))->violations),
            ['request.body.schema'],
        );
    }

    /** @return array<string, mixed> */
    private function treeDocument(string $version): array
    {
        $note = str_starts_with($version, '3.0.') ? ['type' => 'string', 'nullable' => true] : ['type' => ['string', 'null']];
        $schema = ['$ref' => '#/components/schemas/Node'];

        return ['openapi' => $version, 'info' => ['title' => 't', 'version' => '1'],
            'paths' => ['/tree' => ['post' => [
                'operationId' => 'tree.create',
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $schema]]],
                'responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => $schema]]]],
            ]]],
            'components' => ['schemas' => ['Node' => [
                'type' => 'object',
                'required' => ['name', 'id'],
                'additionalProperties' => false,
                'properties' => [
                    'id' => ['type' => 'integer', 'readOnly' => true],
                    'name' => ['type' => 'string'],
                    'note' => $note,
                    'children' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Node']],
                ],
            ]]],
        ];
    }

    /**
     * The byte budget measures the document; this one measures what it
     * expands into, which for YAML aliases is unrelated.
     */
    public function refusesADocumentOverTheConfiguredNodeBudget(): void
    {
        $document = ['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => [
            'parameters' => [['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => range(1, 40)]]],
            'responses' => ['200' => []],
        ]]]];

        try {
            Contract::fromArray($document, new Limits(documentNodes: 20));
            Assert::true(actual: false, message: 'Expected the node budget to refuse the document');
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'OpenAPI document expands to more than 20 nodes');
        }

        Assert::same(Contract::fromArray($document, new Limits(documentNodes: 200))->operations()[0]->path, '/h');
    }

    /**
     * Resolution visits a shared component once per use, so it is bounded
     * by a budget of its own — the caller's, since the largest published
     * descriptions need more of it than a small default would give.
     */
    public function refusesADocumentOverTheConfiguredResolutionBudget(): void
    {
        $document = ['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => [
            'parameters' => [['name' => 'q', 'in' => 'query', 'schema' => ['$ref' => '#/components/schemas/Q']]],
            'responses' => ['200' => []],
        ]]], 'components' => ['schemas' => ['Q' => ['type' => 'string']]]];

        try {
            Contract::fromArray($document, new Limits(resolvedNodes: 5));
            Assert::true(actual: false, message: 'Expected the resolution budget to refuse the document');
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'OpenAPI document exceeds the reference-resolution budget of 5 nodes');
        }

        Assert::same(Contract::fromArray($document, new Limits(resolvedNodes: 100))->operations()[0]->path, '/h');
    }

    /**
     * Resolving the Path Item already walks its parameters, request body and
     * responses. Re-resolving each of those below used to charge the same
     * schema tree several times against the reference-resolution budget.
     */
    public function resolvedPathItemChildrenAreNotChargedAgain(): void
    {
        $properties = [];
        for ($index = 0; $index < 80; $index++) {
            $properties['field' . $index] = ['type' => 'string'];
        }
        $reference = ['$ref' => '#/components/schemas/Large'];
        $document = [
            'openapi' => '3.1.0',
            'paths' => ['/h' => ['get' => [
                'parameters' => [['name' => 'q', 'in' => 'query', 'schema' => $reference]],
                'requestBody' => ['content' => ['application/json' => ['schema' => $reference]]],
                'responses' => ['200' => ['content' => ['application/json' => ['schema' => $reference]]]],
            ]]],
            'components' => ['schemas' => ['Large' => ['type' => 'object', 'properties' => $properties]]],
        ];

        $contract = Contract::fromArray($document, new Limits(resolvedNodes: 128));

        Assert::same(count($contract->operations()), 1);
    }

    public function countsEveryNodeOfADocumentOnce(): void
    {
        Assert::same(DocumentNodes::within(['a' => 1, 'b' => ['c' => 2]], 100), 3);
        Assert::same(DocumentNodes::within([], 100), 0);
        Assert::same(DocumentNodes::within(['a' => 1, 'b' => 2], 2), 2);
        Assert::null(DocumentNodes::within(['a' => 1, 'b' => 2], 1));
        // The count stops at the budget, so an oversized document costs the
        // budget rather than its own size.
        Assert::null(DocumentNodes::within(['a' => range(1, 10_000)], 3));
    }

    public function refusesADocumentOverTheConfiguredByteBudget(): void
    {
        $json = '{"openapi":"3.1.0","paths":{"/h":{"get":{"responses":{"200":{}}}}}}';

        try {
            Contract::fromJson($json, 'tiny.json', new Limits(documentBytes: 10));
            Assert::true(actual: false, message: 'Expected the configured document budget to refuse the document');
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'OpenAPI document "tiny.json" exceeds 10 bytes');
        }

        Assert::same(
            Contract::fromJson($json, 'tiny.json', new Limits(documentBytes: strlen($json)))->operations()[0]->path,
            '/h',
        );
    }

    public function acceptsADocumentAtTheExactByteBudget(): void
    {
        $json = '{"openapi":"3.1.0","paths":{"/h":{"get":{"responses":{"200":{}}}}}}';
        $json .= str_repeat(' ', Limits::DEFAULT_DOCUMENT_BYTES - strlen($json));
        Assert::same(strlen($json), Limits::DEFAULT_DOCUMENT_BYTES);

        Assert::same(Contract::fromJson($json)->operations()[0]->path, '/h');

        $path = tempnam(sys_get_temp_dir(), 'openapi-');
        if ($path === false) {
            throw new \RuntimeException('Unable to allocate temporary file');
        }
        file_put_contents($path, $json);

        try {
            Assert::same(Contract::fromFile($path)->operations()[0]->path, '/h');
        } finally {
            unlink($path);
        }
    }

    public function honorsTheJsonDepthBudgetBoundary(): void
    {
        $nested = static fn(int $depth): string => sprintf(
            '{"openapi":"3.1.0","x-deep":%s1%s,"paths":{"/h":{"get":{"responses":{"200":{}}}}}}',
            str_repeat('[', $depth),
            str_repeat(']', $depth),
        );

        Assert::same(Contract::fromJson($nested(62))->operations()[0]->path, '/h');

        Expect::exception(InvalidContract::class);
        Contract::fromJson($nested(63));
    }

    public function reportsExactLoaderMessages(): void
    {
        try {
            Contract::fromJson('{broken');
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'OpenAPI document "openapi.json" is not valid JSON');
        }

        try {
            Contract::fromJson('[]');
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'OpenAPI document must decode to an object');
        }

        try {
            Contract::fromFile('/path/that/does/not/exist.json');
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'OpenAPI document "/path/that/does/not/exist.json" is not readable');
        }
    }

    public function rejectsAScalarJsonDocument(): void
    {
        Expect::exception(InvalidContract::class);

        Contract::fromJson('42');
    }

    public function loadsYamlDocumentsRegardlessOfExtensionCase(): void
    {
        $yaml = "openapi: '3.1.0'\npaths:\n  /h:\n    get:\n      responses:\n        '200': {}\n";
        foreach (['.yaml', '.YAML', '.yml', '.YML'] as $extension) {
            $base = tempnam(sys_get_temp_dir(), 'openapi-');
            if ($base === false) {
                throw new \RuntimeException('Unable to allocate temporary file');
            }
            $path = $base . $extension;
            file_put_contents($path, $yaml);

            try {
                Assert::same(Contract::fromFile($path)->operations()[0]->path, '/h');
            } finally {
                unlink($path);
                unlink($base);
            }
        }
    }

    public function reportsAYamlParseFailureAsAContractError(): void
    {
        $base = tempnam(sys_get_temp_dir(), 'openapi-');
        if ($base === false) {
            throw new \RuntimeException('Unable to allocate temporary file');
        }
        $path = $base . '.yaml';
        file_put_contents($path, "openapi: '3.1.0'\npaths: [unclosed\n");

        try {
            Contract::fromFile($path);
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            // The parser is symfony/yaml, an optional dependency; its
            // `ParseException` used to leave `fromFile()` as itself.
            Assert::same($exception->getMessage(), sprintf('OpenAPI YAML document "%s" is not valid YAML', basename($path)));
            Assert::true($exception->getPrevious() instanceof \Throwable);
        } finally {
            unlink($path);
            unlink($base);
        }
    }

    public function rejectsAMalformedRequestBodyDeclaration(): void
    {
        try {
            Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/b' => ['post' => [
                'requestBody' => 'invalid',
                'responses' => ['204' => []],
            ]]]]);
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            // The response side has always rejected the same shape. A body
            // declaration read as "there is no body" made the two directions
            // disagree about one document.
            Assert::same($exception->getMessage(), 'OpenAPI requestBody of operation POST /b must be an object');
        }

        try {
            Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/b' => ['post' => [
                'requestBody' => ['content' => 'invalid'],
                'responses' => ['204' => []],
            ]]]]);
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'OpenAPI content of requestBody of operation POST /b must be an object');
        }
    }

    public function rejectsParametersThatAreNotALIstOfDeclarations(): void
    {
        try {
            Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/p' => [
                'parameters' => 'invalid',
                'get' => ['responses' => ['204' => []]],
            ]]]);
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'OpenAPI parameters of path item "/p" must be a list');
        }

        try {
            Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/p' => ['get' => [
                'parameters' => ['id' => ['name' => 'id', 'in' => 'query']],
                'responses' => ['204' => []],
            ]]]]);
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'OpenAPI parameters of operation GET /p must be a list');
        }
    }

    #[DataProvider('nonBooleanFlagProvider')]
    public function rejectsANonBooleanFlag(array $document, string $message): void
    {
        try {
            Contract::fromArray($document);
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), $message);
        }
    }

    public static function nonBooleanFlagProvider(): iterable
    {
        $operation = static fn(array $fields): array => ['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => [
            'responses' => ['200' => []],
            ...$fields,
        ]]]];

        yield 'parameter required' => [
            $operation(['parameters' => [['name' => 'id', 'in' => 'query', 'required' => 'true']]]),
            'OpenAPI required of parameter "id" must be a boolean',
        ];
        yield 'parameter explode' => [
            $operation(['parameters' => [['name' => 'id', 'in' => 'query', 'explode' => 'yes']]]),
            'OpenAPI explode of parameter "id" must be a boolean',
        ];
        yield 'parameter allowReserved' => [
            $operation(['parameters' => [['name' => 'id', 'in' => 'query', 'allowReserved' => 1]]]),
            'OpenAPI allowReserved of parameter "id" must be a boolean',
        ];
        yield 'response header required' => [
            ['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => ['responses' => [
                '200' => ['headers' => ['X-R' => ['required' => 'true']]],
            ]]]]],
            'OpenAPI required of header "X-R" of response "200" of operation GET /h must be a boolean',
        ];
        yield 'request body required' => [
            ['openapi' => '3.1.0', 'paths' => ['/b' => ['post' => [
                'requestBody' => ['required' => 'true', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
                'responses' => ['204' => []],
            ]]]],
            'OpenAPI required of requestBody of operation POST /b must be a boolean',
        ];
    }

    public function rejectsSchemasTheBackendCouldNeverBeHanded(): void
    {
        // YAML spells both, and every route to the backend goes through
        // `json_encode`, which cannot express either. Discovering that on the
        // first request that used the schema made a document defect a raw
        // `JsonException` out of a validate call.
        try {
            Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => [
                'parameters' => [['name' => 'n', 'in' => 'query', 'schema' => ['type' => 'number', 'multipleOf' => NAN]]],
                'responses' => ['200' => []],
            ]]]]);
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::string($exception->getMessage())->contains('OpenAPI parameter schema cannot be encoded for validation');
        }

        try {
            Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/b' => ['post' => [
                'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'number', 'maximum' => INF]]]],
                'responses' => ['204' => []],
            ]]]]);
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::string($exception->getMessage())->contains('OpenAPI schema of media type "application/json" of requestBody of operation POST /b cannot be encoded for validation');
        }
    }

    public function rejectsAMalformedEncodingHeaderSchema(): void
    {
        try {
            Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/b' => ['post' => [
                'requestBody' => ['content' => ['multipart/form-data' => [
                    'schema' => ['type' => 'object', 'properties' => ['file' => ['type' => 'string']]],
                    'encoding' => ['file' => ['headers' => ['X-Trace' => ['schema' => [['type' => 'string']]]]]],
                ]]],
                'responses' => ['204' => []],
            ]]]]);
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same(
                $exception->getMessage(),
                'OpenAPI schema of header "X-Trace" of encoding "file" of media type "multipart/form-data" of requestBody of operation POST /b must be an object',
            );
        }
    }

    /**
     * The same document, read under the two dialects, has to mean two
     * different things: 3.0 ignores what sits next to a `$ref`, 3.1 applies
     * it in addition to what the reference brings.
     */
    #[DataProvider('refSiblingProvider')]
    public function readsRefSiblingsByDialect(string $version, string $query, bool $valid): void
    {
        $contract = Contract::fromArray([
            'openapi' => $version,
            'paths' => ['/n' => ['get' => [
                'parameters' => [['name' => 'n', 'in' => 'query', 'schema' => ['$ref' => '#/components/schemas/Count', 'maximum' => 10]]],
                'responses' => ['204' => []],
            ]]],
            'components' => ['schemas' => ['Count' => ['type' => 'integer', 'minimum' => 1]]],
        ]);

        Assert::same($contract->validateRequest(new ServerRequest('GET', '/n?' . $query))->isValid(), $valid);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function refSiblingProvider(): iterable
    {
        yield '3.1 within both bounds' => ['3.1.0', 'n=5', true];
        yield '3.1 breaks the sibling maximum' => ['3.1.0', 'n=20', false];
        yield '3.1 breaks the referenced minimum' => ['3.1.0', 'n=0', false];
        // 3.0 ignores the sibling entirely, so only the referenced bound holds.
        yield '3.0 ignores the sibling maximum' => ['3.0.3', 'n=20', true];
        yield '3.0 keeps the referenced minimum' => ['3.0.3', 'n=0', false];
    }

    /**
     * A body schema is reached by descending into a `schema` key rather than
     * by being handed to the resolver as one, so the two positions have to
     * agree about what a sibling means.
     */
    public function readsRefSiblingsOfABodySchemaTheSameWay(): void
    {
        $contract = Contract::fromArray([
            'openapi' => '3.1.0',
            'paths' => ['/b' => ['post' => [
                'requestBody' => ['required' => true, 'content' => ['application/json' => [
                    'schema' => ['$ref' => '#/components/schemas/Count', 'maximum' => 10],
                ]]],
                'responses' => ['204' => []],
            ]]],
            'components' => ['schemas' => ['Count' => ['type' => 'integer', 'minimum' => 1]]],
        ]);
        $post = static fn(string $body): Request => new Request('POST', '/b', ['Content-Type' => 'application/json'], $body);

        Assert::true($contract->validateRequest($post('5'))->isValid());
        Assert::same($contract->validateRequest($post('20'))->violations[0]->code, 'request.body.schema');
        Assert::same($contract->validateRequest($post('0'))->violations[0]->code, 'request.body.schema');
    }

    /**
     * A Parameter Object reached through a reference is not a Schema Object,
     * and reading it as one would apply its siblings instead of ignoring them
     * — here, quietly making a required parameter optional.
     */
    public function ignoresSiblingsOfAParameterReference(): void
    {
        $contract = Contract::fromArray([
            'openapi' => '3.1.0',
            'paths' => ['/p' => ['get' => [
                'parameters' => [['$ref' => '#/components/parameters/Id', 'required' => false, 'description' => 'mine']],
                'responses' => ['204' => []],
            ]]],
            'components' => ['parameters' => ['Id' => [
                'name' => 'id',
                'in' => 'query',
                'required' => true,
                'schema' => ['type' => 'integer'],
            ]]],
        ]);

        Assert::true($contract->operations()[0]->parameters[0]['required']);
        Assert::same($contract->validateRequest(new ServerRequest('GET', '/p'))->violations[0]->code, 'request.parameter.missing');
    }

    /**
     * Every way this package can refuse an exchange answers to one type, so
     * "handle anything the contract can throw" does not have to be spelled as
     * the current list of classes and rechecked on every upgrade.
     */
    #[DataProvider('contractFailureProvider')]
    public function raisesOneTypeForEveryWayAContractCanFail(callable $failure, string $expected): void
    {
        try {
            $failure();
            Assert::true(actual: false);
        } catch (ContractException $exception) {
            Assert::instanceOf($exception, $expected);
        }
    }

    /** @return iterable<string, array{callable(): mixed, class-string}> */
    public static function contractFailureProvider(): iterable
    {
        $contract = static fn(): Contract => Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => [
            'parameters' => [['name' => 'id', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer']]],
            'responses' => ['200' => []],
        ]]]]);

        yield 'unsupported version' => [
            static fn(): Contract => Contract::fromArray(['openapi' => '2.0', 'paths' => ['/h' => []]]),
            UnsupportedVersion::class,
        ];
        yield 'malformed document' => [
            static fn(): Contract => Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => 'invalid']]]),
            InvalidContract::class,
        ];
        yield 'unsupported serialization' => [
            static fn(): Contract => Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => [
                'parameters' => [['name' => 'id', 'in' => 'query', 'style' => 'label']],
                'responses' => ['200' => []],
            ]]]]),
            UnsupportedSerialization::class,
        ];
        yield 'unmatched request' => [
            static fn(): MatchedOperation => $contract()->requireMatch(new ServerRequest('GET', '/nope')),
            UnknownOperation::class,
        ];
        yield 'failed validation' => [
            static fn(): null => $contract()->validateRequest(new ServerRequest('GET', '/h'))->assertValid(),
            ContractViolation::class,
        ];
    }

    /**
     * A subschema is checked where the document is compiled, not on the first
     * message that reaches it. Read lazily, an unreadable `items` surfaced as
     * "this response header cannot be deserialized" or "this form property
     * cannot be deserialized" — the document's defect blamed on the traffic.
     */
    #[DataProvider('malformedSubschemaProvider')]
    public function rejectsAnUnreadableSubschemaWhereItIsWritten(array $document, string $message): void
    {
        try {
            Contract::fromArray($document);
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), $message);
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function malformedSubschemaProvider(): iterable
    {
        $broken = [['type' => 'string']];
        $response = static fn(array $definition): array => ['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => [
            'responses' => ['200' => $definition],
        ]]]];
        $body = static fn(array $schema): array => ['openapi' => '3.1.0', 'paths' => ['/b' => ['post' => [
            'requestBody' => ['content' => ['application/json' => ['schema' => $schema]]],
            'responses' => ['204' => []],
        ]]]];

        yield 'items of a parameter schema' => [
            ['openapi' => '3.1.0', 'paths' => ['/q' => ['get' => [
                'parameters' => [['name' => 'ids', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => $broken]]],
                'responses' => ['204' => []],
            ]]]],
            'OpenAPI items of parameter schema must be an object',
        ];
        yield 'items of a response header schema' => [
            $response(['headers' => ['X-Tags' => ['schema' => ['type' => 'array', 'items' => $broken]]]]),
            'OpenAPI items of header "X-Tags" of response "200" of operation GET /h must be an object',
        ];
        yield 'a property of a body schema' => [
            $body(['type' => 'object', 'properties' => ['tags' => $broken]]),
            'OpenAPI properties "tags" of media type "application/json" of requestBody of operation POST /b must be an object',
        ];
        yield 'a member of allOf' => [
            $body(['allOf' => [['type' => 'object'], 'invalid']]),
            'OpenAPI allOf[1] of media type "application/json" of requestBody of operation POST /b must be an object',
        ];
        // `oneOf` without an `allOf` before it: the walk must reach every
        // keyword of the group, not stop at the first one the schema omits.
        yield 'a member of oneOf' => [
            $body(['oneOf' => [['type' => 'object'], $broken]]),
            'OpenAPI oneOf[1] of media type "application/json" of requestBody of operation POST /b must be an object',
        ];
        yield 'allOf that is not a list' => [
            $body(['allOf' => ['a' => ['type' => 'object']]]),
            'OpenAPI allOf of media type "application/json" of requestBody of operation POST /b must be a list of schemas',
        ];
        yield 'additionalProperties of a nested schema' => [
            $body(['type' => 'object', 'properties' => ['x' => ['type' => 'object', 'additionalProperties' => $broken]]]),
            'OpenAPI additionalProperties of properties "x" of media type "application/json" of requestBody of operation POST /b must be an object',
        ];
        yield 'keys of a nested schema' => [
            $body(['type' => 'object', 'properties' => ['x' => ['type' => 'string', 0 => 'malformed']]]),
            'OpenAPI schema keys of properties "x" of media type "application/json" of requestBody of operation POST /b must be strings',
        ];
    }

    /**
     * The readable-but-unconstraining forms a subschema may take, so the walk
     * above cannot be tightened into rejecting legal documents.
     */
    public function compilesSubschemasThatAreReadable(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/b' => ['post' => [
            'requestBody' => ['content' => ['application/json' => ['schema' => [
                'type' => 'object',
                'properties' => ['x' => true, 'y' => ['type' => 'string'], '2020' => ['type' => 'integer']],
                'additionalProperties' => false,
                'not' => ['type' => 'null'],
                'allOf' => [['type' => 'object']],
                '$defs' => ['Named' => ['type' => 'string']],
            ]]]],
            'responses' => ['204' => []],
        ]]]]);

        Assert::same(count($contract->operations()), 1);
    }

    /**
     * RFC 3986 makes `/pets` and `/pets/` different resources. Trimming both
     * ends of both sides let a document declaring both compile and then
     * answer both requests with the same operation, leaving the other
     * unreachable.
     */
    #[DataProvider('trailingSlashProvider')]
    public function readsATrailingSlashAsPartOfThePath(string $target, ?string $expected): void
    {
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => [
            '/pets' => ['get' => ['operationId' => 'noSlash', 'responses' => ['200' => []]]],
            '/pets/' => ['get' => ['operationId' => 'withSlash', 'responses' => ['200' => []]]],
        ]]);

        Assert::same($contract->match(new ServerRequest('GET', $target))?->operation->key, $expected);
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function trailingSlashProvider(): iterable
    {
        yield 'without the slash' => ['/pets', 'noSlash'];
        yield 'with the slash' => ['/pets/', 'withSlash'];
        yield 'repeated slashes are not the same path' => ['/pets//', null];
        yield 'a doubled leading slash is not the same path' => ['//pets', null];
    }

    /**
     * The diagnostic for an unmatched request used to carry the whole URI,
     * query string included, and print it verbatim — while the redaction that
     * guards `actual` found the credential *inside* that same value and
     * redacted the line below it.
     */
    public function keepsTheQueryStringOutOfTheDiagnostic(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/pets' => ['get' => [
            'responses' => ['200' => []],
        ]]]]);

        $result = $contract->validateRequest(new ServerRequest('GET', 'https://api.test/admin/export?api_key=SECRET&token=T0K3N'));
        $rendered = (new ValidationResultFormatter())->format($result);

        Assert::same($result->violations[0]->instancePath, '/admin/export');
        Assert::false(str_contains($rendered, 'SECRET'));
        Assert::false(str_contains($rendered, 'T0K3N'));
        Assert::string($rendered)->contains('/admin/export');
    }

    /**
     * `$ref` is a keyword only where the specification puts one. Inside an
     * `example`, an Example Object's `value`, a Schema Object's data
     * keywords, and a specification extension, it is a member of the author's
     * payload — resolving it refused documents that merely showed one, and
     * replaced the example the document declared with a piece of the document
     * itself.
     */
    #[DataProvider('dataPositionProvider')]
    public function leavesARefInsideDataExactlyAsWritten(array $document, callable $read, mixed $expected): void
    {
        $contract = Contract::fromArray($document);

        Assert::same($read($contract), $expected);
    }

    /** @return iterable<string, array{array<string, mixed>, callable(Contract): mixed, mixed}> */
    public static function dataPositionProvider(): iterable
    {
        $leak = ['components' => ['schemas' => ['Leak' => ['type' => 'string', 'x-secret' => 'internal']]]];
        $pointer = ['$ref' => '#/components/schemas/Leak'];
        $parameter = static fn(array $extra): array => ['openapi' => '3.1.0', 'paths' => ['/q' => ['get' => [
            'parameters' => [['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'object'], ...$extra]],
            'responses' => ['204' => []],
        ]]]] + $leak;

        yield 'a parameter example' => [
            $parameter(['example' => $pointer]),
            static fn(Contract $c): mixed => $c->operations()[0]->parameters[0]['example'],
            $pointer,
        ];
        yield "an example object's value" => [
            $parameter(['examples' => ['sample' => ['value' => $pointer]]]),
            static fn(Contract $c): mixed => $c->operations()[0]->parameters[0]['examples'],
            ['sample' => ['value' => $pointer]],
        ];
        yield 'a schema default' => [
            ['openapi' => '3.1.0', 'paths' => ['/q' => ['get' => [
                'parameters' => [['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'object', 'default' => $pointer]]],
                'responses' => ['204' => []],
            ]]]] + $leak,
            static fn(Contract $c): mixed => $c->operations()[0]->parameters[0]['schema']['default'],
            $pointer,
        ];
        yield 'a media type example' => [
            ['openapi' => '3.1.0', 'paths' => ['/b' => ['post' => [
                'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'object'], 'example' => $pointer]]],
                'responses' => ['204' => []],
            ]]]] + $leak,
            static fn(Contract $c): mixed => $c->operations()[0]->requestBody['content']['application/json']['example'],
            $pointer,
        ];
        // Not a pointer this package could resolve even if it tried: a
        // document that merely shows such a payload used to be refused.
        yield 'a remote-looking pointer in an example' => [
            $parameter(['example' => ['$ref' => 'https://example.test/thing']]),
            static fn(Contract $c): mixed => $c->operations()[0]->parameters[0]['example'],
            ['$ref' => 'https://example.test/thing'],
        ];
        yield 'a specification extension' => [
            ['openapi' => '3.1.0', 'paths' => ['/q' => ['get' => [
                'x-config' => ['$ref' => 'https://vendor.test/config.json'],
                'responses' => ['204' => []],
            ]]]],
            static fn(Contract $c): mixed => $c->operations()[0]->key,
            'GET /q',
        ];
    }

    /**
     * The other half of the rule: an Example Object reached through `$ref` is
     * a reference and stays one.
     */
    public function resolvesAnExampleObjectReachedThroughARef(): void
    {
        $contract = Contract::fromArray([
            'openapi' => '3.1.0',
            'paths' => ['/q' => ['get' => [
                'parameters' => [['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string'],
                    'examples' => ['sample' => ['$ref' => '#/components/examples/Sample']]]],
                'responses' => ['204' => []],
            ]]],
            'components' => ['examples' => ['Sample' => ['summary' => 's', 'value' => 'hello']]],
        ]);

        Assert::same($contract->operations()[0]->parameters[0]['examples'], ['sample' => ['summary' => 's', 'value' => 'hello']]);
    }

    /**
     * Both specifications, in the same words: "If `in` is `"header"` and the
     * `name` field is `"Accept"`, `"Content-Type"` or `"Authorization"`, the
     * parameter definition SHALL be ignored." HTTP gives those three a meaning
     * of their own, and OpenAPI describes them elsewhere.
     */
    #[DataProvider('ignoredHeaderProvider')]
    public function ignoresTheHeaderParametersTheSpecificationReserves(string $name, bool $ignored): void
    {
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => [
            'parameters' => [['name' => $name, 'in' => 'header', 'required' => true, 'schema' => ['type' => 'integer']]],
            'responses' => ['204' => []],
        ]]]]);

        Assert::same($contract->operations()[0]->parameters === [], $ignored);
        Assert::same($contract->validateRequest(new ServerRequest('GET', '/h'))->isValid(), $ignored);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function ignoredHeaderProvider(): iterable
    {
        yield 'Accept' => ['Accept', true];
        yield 'Content-Type' => ['Content-Type', true];
        yield 'Authorization' => ['Authorization', true];
        yield 'any case spelling' => ['authorization', true];
        yield 'a header of the same family that is not reserved' => ['Accept-Language', false];
        yield 'an ordinary header' => ['X-Trace', false];
    }

    /**
     * The dialects disagree, so the package follows each: OAS 3.0 says
     * `requestBody` on GET, HEAD and DELETE "SHALL be ignored by consumers",
     * while 3.1 permits it and only advises against it.
     */
    #[DataProvider('bodylessMethodProvider')]
    public function readsARequestBodyOnABodylessMethodByDialect(string $version, string $method, bool $valid): void
    {
        $contract = Contract::fromArray(['openapi' => $version, 'paths' => ['/g' => [strtolower($method) => [
            'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
            'responses' => ['204' => []],
        ]]]]);

        Assert::same($contract->validateRequest(new ServerRequest($method, '/g'))->isValid(), $valid);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function bodylessMethodProvider(): iterable
    {
        yield '3.0 GET' => ['3.0.3', 'GET', true];
        yield '3.0 HEAD' => ['3.0.3', 'HEAD', true];
        yield '3.0 DELETE' => ['3.0.3', 'DELETE', true];
        yield '3.0 POST is unaffected' => ['3.0.3', 'POST', false];
        yield '3.1 GET is validated' => ['3.1.0', 'GET', false];
        yield '3.1 POST' => ['3.1.0', 'POST', false];
    }

    /**
     * A parameter is unique by name and location. Declared twice inside one
     * list it is an ambiguity nobody can resolve — reading the last silently
     * dropped whichever declaration was stricter. Across the two lists the
     * Operation's declaration replacing the Path Item's is the specification's
     * own rule and stays.
     */
    #[DataProvider('duplicateDeclarationProvider')]
    public function rejectsAParameterDeclaredTwiceInOneList(array $paths, ?string $message, int $compiled = 0): void
    {
        try {
            $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => $paths]);
            Assert::null($message);
            Assert::same(count($contract->operations()[0]->parameters), $compiled);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), $message);
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string|null, 2?: int}> */
    public static function duplicateDeclarationProvider(): iterable
    {
        $strict = ['name' => 'n', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer', 'maximum' => 5]];
        $loose = ['name' => 'n', 'in' => 'query', 'schema' => ['type' => 'string']];

        yield 'twice in the operation list' => [
            ['/q' => ['get' => ['parameters' => [$strict, $loose], 'responses' => ['204' => []]]]],
            'Duplicate OpenAPI parameter "n" in query of operation GET /q',
        ];
        yield 'twice in the path item list' => [
            ['/q' => ['parameters' => [$strict, $loose], 'get' => ['responses' => ['204' => []]]]],
            'Duplicate OpenAPI parameter "n" in query of path item "/q"',
        ];
        // Header names are case-insensitive, so these are the same parameter.
        yield 'twice under different header casings' => [
            ['/q' => ['get' => ['parameters' => [
                ['name' => 'X-Trace', 'in' => 'header', 'schema' => ['type' => 'string']],
                ['name' => 'x-trace', 'in' => 'header', 'schema' => ['type' => 'string']],
            ], 'responses' => ['204' => []]]]],
            'Duplicate OpenAPI parameter "x-trace" in header of operation GET /q',
        ];
        // The specification's own override: same name, the Operation wins.
        yield 'the operation overrides the path item' => [
            ['/q' => ['parameters' => [$strict], 'get' => ['parameters' => [$loose], 'responses' => ['204' => []]]]],
            null,
            1,
        ];
        // Same name, different locations: two parameters, not a duplicate.
        yield 'the same name in two locations' => [
            ['/q' => ['get' => ['parameters' => [
                $strict,
                ['name' => 'n', 'in' => 'header', 'schema' => ['type' => 'string']],
            ], 'responses' => ['204' => []]]]],
            null,
            2,
        ];
    }

    /**
     * A webhook is a Path Item without a path (#158): compiled from the 3.1
     * `webhooks` map, validated by name, absent from matching.
     */
    public function compilesAndValidatesWebhookOperations(): void
    {
        $contract = Contract::fromArray([
            'openapi' => '3.1.0',
            'webhooks' => [
                'x-internal' => ['post' => ['responses' => ['204' => []]]],
                'newPet' => [
                    'parameters' => [['name' => 'X-Signature', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string']]],
                    'post' => [
                        'operationId' => 'new-pet',
                        'parameters' => [['name' => 'token', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string']]],
                        'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'required' => ['id'],
                            'properties' => ['id' => ['type' => 'integer']],
                        ]]]],
                        'responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object', 'required' => ['ok'], 'properties' => ['ok' => ['type' => 'boolean']]]]]]],
                    ],
                    'delete' => ['responses' => ['204' => []]],
                ],
            ],
        ]);

        Assert::same($contract->operations(), []);
        Assert::same(array_keys($contract->webhooks()), ['newPet']);
        Assert::same(
            array_map(static fn(Operation $operation): string => $operation->key, $contract->webhooks()['newPet']),
            ['new-pet', 'WEBHOOK DELETE newPet'],
        );
        $operation = $contract->operation('new-pet');
        Assert::same($operation->webhook, 'newPet');
        Assert::same($operation->path, '');
        Assert::same($operation->servers, []);
        Assert::same($contract->operation('WEBHOOK DELETE newPet')->webhook, 'newPet');
        Assert::null($contract->match(new ServerRequest('POST', '/newPet')));
        Assert::same($contract->validateRequest(new ServerRequest('POST', '/newPet'))->violations[0]->code, 'request.operation.unknown');

        $headers = ['Content-Type' => 'application/json', 'X-Signature' => 'sig'];
        Assert::true($contract->validateWebhook('newPet', new ServerRequest('POST', '/ignored?token=ok', $headers, '{"id":1}'))->isValid());
        Assert::true($contract->validateWebhook('newPet', new ServerRequest('DELETE', 'https://receiver.example/any/where', ['X-Signature' => 'sig']))->isValid());

        $invalid = $contract->validateWebhook('newPet', new ServerRequest('POST', '/ignored', ['Content-Type' => 'application/json'], '{"id":"bad"}'));
        Assert::same(
            array_map(static fn(Violation $v): array => [$v->code, $v->location, $v->instancePath, $v->specPointer], $invalid->violations),
            [
                ['request.parameter.missing', 'header', 'X-Signature', '/webhooks/newPet/parameters/0'],
                ['request.parameter.missing', 'query', 'token', '/webhooks/newPet/post/parameters/0'],
                ['request.body.schema', 'body', '$.id', '/webhooks/newPet/post/requestBody/content/application~1json/schema'],
            ],
        );
        Assert::same($invalid->violations[2]->keyword, 'type');
        Assert::same($invalid->violations[2]->operation, 'new-pet');

        // The method is read case-insensitively, and both sides' violations are kept.
        $exchange = $contract->validateWebhook(
            'newPet',
            new ServerRequest('post', '/ignored', $headers, '{"id":1}'),
            new Response(200, ['Content-Type' => 'application/json'], '{"ok":"yes"}'),
        );
        Assert::same(
            array_map(static fn(Violation $v): array => [$v->code, $v->instancePath, $v->specPointer], $exchange->violations),
            [
                ['request.parameter.missing', 'token', '/webhooks/newPet/post/parameters/0'],
                ['response.body.schema', '$.ok', '/webhooks/newPet/post/responses/200/content/application~1json/schema'],
            ],
        );
        Assert::same($contract->validateResponse('new-pet', new Response(500))->violations[0]->specPointer, '/webhooks/newPet/post/responses');
        Assert::true($contract->validateResponse('new-pet', new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}'))->isValid());
    }

    public function reportsAWebhookTheDocumentDoesNotDeclare(): void
    {
        $contract = Contract::fromArray([
            'openapi' => '3.1.0',
            'paths' => ['/pets' => ['get' => ['responses' => ['200' => []]]]],
            'webhooks' => ['newPet' => ['post' => ['responses' => ['204' => []]]]],
        ]);

        Assert::same(count($contract->operations()), 1);
        Assert::same($contract->operations()[0]->webhook, null);
        foreach ([
            ['oldPet', 'POST', 'Webhook "oldPet" is not present in the OpenAPI document'],
            ['newPet', 'GET', 'Webhook "newPet" declares no operation for method GET'],
        ] as [$name, $method, $message]) {
            $result = $contract->validateWebhook($name, new ServerRequest($method, '/x'), new Response(204));
            Assert::same(count($result->violations), 1);
            $violation = $result->violations[0];
            Assert::same($violation->code, 'request.operation.unknown');
            Assert::same($violation->operation, 'unknown');
            Assert::same($violation->location, 'request');
            Assert::same($violation->instancePath, '$');
            Assert::same($violation->specPointer, '/webhooks');
            Assert::same($violation->actual, $method . ' ' . $name);
            Assert::same($violation->message, $message);
        }
    }

    public function refusesAWebhookInAnOpenApi30Document(): void
    {
        try {
            Contract::fromArray([
                'openapi' => '3.0.3',
                'paths' => ['/h' => ['get' => ['responses' => ['200' => []]]]],
                'webhooks' => ['newPet' => ['post' => ['responses' => ['200' => []]]]],
            ]);
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'OpenAPI 3.0 does not support a webhooks object');
        }
    }

    /**
     * A 3.1 document may legally declare only `components`. Refusing it is
     * right — nothing is declared for a validator to check — but the message
     * should say that, not that the document is malformed.
     */
    public function saysWhyADocumentWithNeitherPathsNorWebhooksIsRefused(): void
    {
        $message = 'OpenAPI document must contain a non-empty paths or webhooks object: this package validates '
            . 'path and webhook operations, and a document declaring only components has none';
        foreach ([
            ['openapi' => '3.1.0', 'components' => ['schemas' => ['Pet' => ['type' => 'object']]]],
            ['openapi' => '3.1.0', 'paths' => [], 'webhooks' => []],
        ] as $document) {
            try {
                Contract::fromArray($document);
                Assert::true(actual: false);
            } catch (InvalidContract $exception) {
                Assert::same($exception->getMessage(), $message);
            }
        }
    }

    #[DataProvider('malformedWebhooksProvider')]
    public function refusesAMalformedWebhooksMap(array $webhooks, string $message): void
    {
        try {
            Contract::fromArray([
                'openapi' => '3.1.0',
                'paths' => ['/pets' => ['post' => ['operationId' => 'pets.create', 'responses' => ['201' => []]]]],
                'webhooks' => $webhooks,
            ]);
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), $message);
        }
    }

    /** @return iterable<string, array{array<array-key, mixed>|string, string}> */
    public static function malformedWebhooksProvider(): iterable
    {
        yield 'not an object' => [['post'], 'OpenAPI webhooks keys must be non-empty strings'];
        yield 'empty name' => [['' => ['post' => ['responses' => ['204' => []]]]], 'OpenAPI webhooks keys must be non-empty strings'];
        yield 'not a path item' => [['newPet' => 'post'], 'OpenAPI webhook "newPet" must be an object'];
        yield 'operation not an object' => [['newPet' => ['post' => 'yes']], 'Webhook operation at POST "newPet" must be an object'];
        yield 'parameters not a list' => [['newPet' => ['post' => ['parameters' => 'x', 'responses' => ['204' => []]]]], 'OpenAPI parameters of webhook operation POST "newPet" must be a list'];
        yield 'path item parameters not a list' => [['newPet' => ['parameters' => 'x', 'post' => ['responses' => ['204' => []]]]], 'OpenAPI parameters of webhook "newPet" must be a list'];
        yield 'invalid operationId' => [['newPet' => ['post' => ['operationId' => '', 'responses' => ['204' => []]]]], 'Webhook operation at POST "newPet" has an invalid operationId'];
        yield 'no operation' => [['newPet' => ['description' => 'later']], 'OpenAPI webhook "newPet" declares no operations'];
        yield 'identity shared with a path operation' => [['newPet' => ['post' => ['operationId' => 'pets.create', 'responses' => ['204' => []]]]], 'Duplicate operation identity "pets.create"'];
        yield 'identity shared between webhooks' => [
            [
                'a' => ['post' => ['operationId' => 'same', 'responses' => ['204' => []]]],
                'b' => ['post' => ['operationId' => 'same', 'responses' => ['204' => []]]],
            ],
            'Duplicate operation identity "same"',
        ];
        yield 'path parameter' => [
            ['newPet' => ['post' => ['parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]], 'responses' => ['204' => []]]]],
            'Webhook "newPet" declares path parameter "id", but a webhook has no path',
        ];
        yield 'path parameter on the path item' => [
            ['newPet' => ['parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]], 'post' => ['responses' => ['204' => []]]]],
            'Webhook "newPet" declares path parameter "id", but a webhook has no path',
        ];
    }

    public function refusesPathsAndWebhooksThatAreNotObjects(): void
    {
        foreach ([
            [['openapi' => '3.1.0', 'paths' => 'none'], 'OpenAPI paths must be an object'],
            [['openapi' => '3.1.0', 'webhooks' => 'none'], 'OpenAPI webhooks must be an object'],
        ] as [$document, $message]) {
            try {
                Contract::fromArray($document);
                Assert::true(actual: false);
            } catch (InvalidContract $exception) {
                Assert::same($exception->getMessage(), $message);
            }
        }
    }

    /**
     * The discriminator names one branch, and the diagnostics follow it
     * (#160): the errors of the branch the value was meant for, or the
     * fact that the value names none. The verdict is the backend's — every
     * branch is still evaluated.
     */
    public function routesBodyDiagnosticsThroughItsDiscriminatorBranch(): void
    {
        $pets = [
            'Cat' => ['type' => 'object', 'required' => ['kind', 'meow'], 'properties' => [
                'kind' => ['type' => 'string'],
                'meow' => ['type' => 'string'],
            ]],
            'Dog' => ['type' => 'object', 'required' => ['kind', 'bark'], 'properties' => [
                'kind' => ['type' => 'string'],
                'bark' => ['type' => 'integer'],
            ]],
        ];
        foreach (['3.1.0', '3.0.3'] as $version) {
            $contract = Contract::fromArray([
                'openapi' => $version,
                'paths' => ['/events' => ['post' => [
                    'operationId' => 'events.receive',
                    'requestBody' => ['content' => ['application/json' => ['schema' => [
                        'oneOf' => [
                            ['$ref' => '#/components/schemas/Cat'],
                            ['$ref' => '#/components/schemas/Dog'],
                        ],
                        'discriminator' => [
                            'propertyName' => 'kind',
                            'mapping' => ['cat' => '#/components/schemas/Cat', 'dog' => 'Dog'],
                        ],
                    ]]]],
                    'responses' => ['204' => []],
                ]]],
                'components' => ['schemas' => $pets],
            ]);
            $validate = static fn(string $body): array => array_map(
                static fn(Violation $v): array => [$v->instancePath, $v->keyword, $v->message],
                $contract->validateRequest(new ServerRequest('POST', '/events', ['Content-Type' => 'application/json'], $body))->violations,
            );

            Assert::same($validate('{"kind":"cat","meow":"m"}'), []);
            Assert::same($validate('{"kind":"cat","meow":3}'), [['$.meow', 'type', 'Request body member "$.meow" does not satisfy "type"']]);
            Assert::same($validate('{"kind":"dog"}'), [['$.bark', 'required', 'Request body member "$.bark" is required and absent']]);
            Assert::same(
                $validate('{"kind":"fox","bark":"x"}'),
                [['$.kind', 'discriminator', 'Request body member "$.kind" is the discriminator, and its value names no branch']],
            );
            // No discriminator value to follow: every branch's leaves, each once.
            Assert::same(
                $validate('{"meow":3}'),
                [
                    ['$.kind', 'required', 'Request body member "$.kind" is required and absent'],
                    ['$.meow', 'type', 'Request body member "$.meow" does not satisfy "type"'],
                    ['$.bark', 'required', 'Request body member "$.bark" is required and absent'],
                ],
            );
            // The compiled branches keep the component's name, which is what
            // the value is matched against.
            $schema = $contract->operation('events.receive')->requestBody['content']['application/json']['schema'];
            Assert::same(
                $schema['oneOf'],
                [
                    ['$ref' => '#/$defs/components.schemas.Cat', 'type' => 'object'],
                    ['$ref' => '#/$defs/components.schemas.Dog', 'type' => 'object'],
                ],
            );
            Assert::same(array_keys($schema['$defs']), ['components.schemas.Cat', 'components.schemas.Dog']);
        }
    }

    public function rejectsMalformedResponseContentAndSchemaKeys(): void
    {
        try {
            Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => ['responses' => [
                '200' => ['content' => [0 => ['schema' => ['type' => 'string']], 'application/json' => []]],
            ]]]]]);
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'OpenAPI content keys of response "200" of operation GET /h must be media type strings');
        }

        try {
            Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => ['responses' => [
                '200' => ['content' => ['application/json' => ['schema' => ['type' => 'object', 0 => 'malformed']]]],
            ]]]]]);
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'OpenAPI schema keys of media type "application/json" of response "200" of operation GET /h must be strings');
        }
    }

    /**
     * Strictness is about shapes this package cannot read, not about
     * declarations that read fine and constrain nothing: a Media Type Object
     * without a schema, the unconstrained boolean schema, and a Header Object
     * that only has to be present all still compile.
     */
    public function compilesReadableDeclarationsThatConstrainNothing(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => ['responses' => [
            '200' => [
                'headers' => ['X-Any' => ['required' => true]],
                'content' => ['application/json' => [], 'text/plain' => ['schema' => true]],
            ],
            '404' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]],
        ]]]]]);

        $operation = $contract->operations()[0];
        Assert::same(array_keys($operation->responses), [200, 404]);
        Assert::same($operation->responseFor(404)['key'], '404');
        Assert::same($operation->responseFor(200)['definition']['headers'], ['X-Any' => ['required' => true]]);
    }

    public function rejectsADocumentThatDeclaresNoOperation(): void
    {
        try {
            Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/a' => [], 'x-internal' => ['get' => ['responses' => ['200' => []]]]]]);
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'OpenAPI document declares no operations');
        }
    }

    public function keepsJsonFilesOnTheJsonLoadingPath(): void
    {
        $base = tempnam(sys_get_temp_dir(), 'openapi-');
        if ($base === false) {
            throw new \RuntimeException('Unable to allocate temporary file');
        }
        $path = $base . '.json';
        file_put_contents($path, '{"openapi":"3.1.0","x-a":1,"x-a":2,"paths":{"/h":{"get":{"responses":{"200":{}}}}}}');

        try {
            Assert::same(Contract::fromFile($path)->operations()[0]->path, '/h');
        } finally {
            unlink($path);
            unlink($base);
        }
    }

    public function matchesLowercaseRequestMethodsAndBareHosts(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => [
            '/' => ['get' => ['responses' => ['200' => []]]],
            '/h' => ['get' => ['responses' => ['200' => []]]],
        ]]);

        $matched = $contract->match(new Request('get', 'http://api.example.com/h'));
        Assert::true($matched instanceof MatchedOperation && $matched->operation->path === '/h');

        $root = $contract->match(new Request('GET', 'http://api.example.com'));
        Assert::true($root instanceof MatchedOperation && $root->operation->path === '/');
    }

    public function scansPastOperationsWithOtherMethods(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => [
            '/a' => ['get' => ['responses' => ['200' => []]]],
            '/b' => ['post' => ['responses' => ['200' => []]]],
        ]]);

        $matched = $contract->match(new Request('POST', '/b'));
        Assert::true($matched instanceof MatchedOperation && $matched->operation->path === '/b');
    }

    public function matchesEveryDeclaredServerBase(): void
    {
        $contract = Contract::fromArray([
            'openapi' => '3.1.0',
            'servers' => [['url' => 'https://api.example.com/v1'], ['url' => 'https://api.example.com/v2']],
            'paths' => ['/x' => ['get' => ['responses' => ['200' => []]]]],
        ]);

        $matched = $contract->match(new Request('GET', 'https://api.example.com/v2/x'));
        Assert::true($matched instanceof MatchedOperation && $matched->operation->path === '/x');
    }

    public function reportsTheUnknownOperationWithNormalizedMethod(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => ['responses' => ['200' => []]]]]]);

        $result = $contract->validateRequest(new Request('post', '/none'));

        Assert::false($result->isValid());
        Assert::same($result->violations[0]->actual, 'POST /none');
        Assert::same($result->violations[0]->message, 'No operation matches POST /none');
    }

    public function exchangeKeepsRequestAndResponseViolations(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => [
            'parameters' => [['name' => 'q', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string']]],
            'responses' => ['200' => []],
        ]]]]);

        $result = $contract->validateExchange(new Request('GET', '/h'), new Response(299));

        Assert::same(
            array_map(static fn(Violation $violation): string => $violation->code, $result->violations),
            ['request.parameter.missing', 'response.status.mismatch'],
        );
    }

    public function compilesParametersIntoAnExactList(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => [
            'parameters' => [
                ['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 2]],
                ['name' => 'q', 'in' => 'header', 'required' => true, 'allowReserved' => true, 'schema' => ['type' => 'string']],
                ['name' => 'X-Trace', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string']],
            ],
            'responses' => ['200' => []],
        ]]]]);

        Assert::same($contract->operations()[0]->parameters, [
            ['name' => 'q', 'in' => 'query', 'required' => false, 'style' => 'form', 'explode' => true, 'allowReserved' => false, 'schema' => ['type' => 'integer', 'minimum' => 2], 'specPointer' => '/paths/~1h/get/parameters/0'],
            ['name' => 'q', 'in' => 'header', 'required' => true, 'style' => 'simple', 'explode' => false, 'allowReserved' => true, 'schema' => ['type' => 'string'], 'specPointer' => '/paths/~1h/get/parameters/1'],
            ['name' => 'X-Trace', 'in' => 'header', 'required' => true, 'style' => 'simple', 'explode' => false, 'allowReserved' => false, 'schema' => ['type' => 'string'], 'specPointer' => '/paths/~1h/get/parameters/2'],
        ]);
    }

    /**
     * A schema this package cannot evaluate is refused by the factory, from
     * every position the validators read a schema at, in the direction they
     * read it in. Each of these used to load and raise `UnsupportedSchema` or
     * `UnsupportedDialect` out of `validateRequest()` / `validateResponse()`
     * — and only for the message that happened to carry the parameter, body
     * or header, which for a middleware is a 500 on live traffic instead of
     * an error at boot.
     *
     * @param array<string, mixed> $document
     */
    #[DataProvider('unsupportedSchemaPositionProvider')]
    public function refusesAnUnsupportedSchemaAtLoadTimeWhereverItIsDeclared(array $document, string $message): void
    {
        try {
            Contract::fromArray($document);
            Assert::true(actual: false, message: 'Expected the document to be refused at load time');
        } catch (InvalidContract $exception) {
            Assert::string($exception->getMessage())->contains($message);
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function unsupportedSchemaPositionProvider(): iterable
    {
        $operation = static fn(array $operation, string $version = '3.1.0'): array => ['openapi' => $version, 'paths' => ['/q' => ['get' => [...$operation, 'responses' => $operation['responses'] ?? ['200' => []]]]]];
        $parameter = static fn(array $schema, string $version = '3.1.0'): array => $operation(['parameters' => [['name' => 'q', 'in' => 'query', 'schema' => $schema]]], $version);
        $response = static fn(array $schema): array => $operation(['responses' => ['200' => ['content' => ['application/json' => ['schema' => $schema]]]]]);

        yield 'a draft-07 $schema on a request body' => [
            ['openapi' => '3.1.0', 'paths' => ['/b' => ['post' => [
                'requestBody' => ['content' => ['application/json' => ['schema' => ['$schema' => 'http://json-schema.org/draft-07/schema#', 'type' => 'object']]]],
                'responses' => ['204' => []],
            ]]]],
            'Unsupported JSON Schema dialect "http://json-schema.org/draft-07/schema#"',
        ];
        yield 'a pattern that is not a regex, nested in a response body' => [$response(['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'pattern' => '(']]]), 'pattern value must be a valid regex'];
        yield 'a 3.0 exclusiveMinimum written as a number, on a response header' => [
            ['openapi' => '3.0.3', 'paths' => ['/q' => ['get' => ['responses' => ['200' => ['headers' => ['X-N' => ['schema' => ['type' => 'integer', 'exclusiveMinimum' => 5]]]]]]]]],
            'OAS 3.0 requires a boolean',
        ];
        yield 'a minimum that is not a number, under items of a parameter' => [$parameter(['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => '5']]), 'minimum must contain a valid number'];
        yield 'nullable under 3.1, in a oneOf branch of a parameter' => [$parameter(['oneOf' => [['type' => 'string'], ['type' => 'integer', 'nullable' => true]]]), 'use a type union containing null in OAS 3.1'];
        yield 'a pattern the backend cannot parse, in an anyOf under additionalProperties' => [$parameter(['type' => 'object', 'additionalProperties' => ['anyOf' => [['type' => 'integer'], ['type' => 'string', 'pattern' => '[']]]]), 'pattern value must be a valid regex'];
    }

    /**
     * The empty schema is the Schema Object with no keywords, on both sides
     * and in a header. It loaded and then raised "Schema must be an object"
     * from the first message that reached it.
     */
    public function readsTheEmptySchemaAsUnconstrained(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/b' => ['post' => [
            'parameters' => [['name' => 'q', 'in' => 'query', 'schema' => []]],
            'requestBody' => ['content' => ['application/json' => ['schema' => []]]],
            'responses' => ['200' => ['headers' => ['X-N' => ['schema' => []]], 'content' => ['application/json' => ['schema' => []]]]],
        ]]]]);

        $request = new ServerRequest('POST', '/b?q=1', ['Content-Type' => 'application/json'], '{"a":1}');
        $response = new Response(200, ['Content-Type' => 'application/json', 'X-N' => 'x'], '[1]');
        Assert::true($contract->validateExchange($request, $response)->isValid());
    }

    /**
     * The warm-up visits exactly the positions the validators read, and no
     * others: the request side is compiled as a request, the response side
     * as a response, and a boolean schema has nothing to compile.
     */
    public function compilesEverySchemaPositionInItsOwnDirection(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/b/{id}' => ['post' => [
            'parameters' => [
                ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['const' => 'p']],
                ['name' => 'X-H', 'in' => 'header'],
            ],
            'requestBody' => ['content' => [
                'application/json' => ['schema' => ['const' => 'body']],
                'multipart/form-data' => ['schema' => ['const' => 'multipart'], 'encoding' => ['file' => ['headers' => ['X-Part' => ['schema' => ['const' => 'part-header']]]]]],
                'text/plain' => ['schema' => false],
            ]],
            'responses' => [
                '200' => ['headers' => ['X-R' => ['schema' => ['const' => 'response-header']], 'X-B' => ['schema' => true]], 'content' => ['application/json' => ['schema' => ['const' => 'response']]]],
                'default' => ['content' => ['application/json' => ['schema' => ['const' => 'default']]]],
            ],
        ]]]]);

        $sites = [];
        foreach ((new OperationSchemas())->of($contract->operations()[0]) as [$schema, $direction]) {
            $sites[] = ($schema['const'] ?? '{}') . '@' . $direction->name;
        }
        Assert::same($sites, [
            'p@Request', '{}@Request', 'body@Request', 'multipart@Request', 'part-header@Request',
            'response@Response', 'response-header@Response', 'default@Response',
        ]);
    }

    /**
     * These keywords do not merely add a check — they re-root or re-target
     * every `$ref` in the document. Passing them to the backend unhandled
     * would let it decide what the document means.
     */
    #[DataProvider('referenceIdentityKeywords')]
    public function rejectsReferenceIdentityKeywords(string $keyword): void
    {
        try {
            Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => [
                'parameters' => [['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string', $keyword => '#x']]],
                'responses' => ['200' => []],
            ]]]])->validateRequest(new Request('GET', '/h?q=x'));
            Assert::true(actual: false, message: 'Expected an unsupported keyword');
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), sprintf('Unsupported schema keyword "%s": reference identity is outside the support matrix', $keyword));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function referenceIdentityKeywords(): iterable
    {
        yield '$id' => ['$id'];
        yield '$anchor' => ['$anchor'];
        yield '$dynamicRef' => ['$dynamicRef'];
        yield '$dynamicAnchor' => ['$dynamicAnchor'];
    }

    /**
     * Every other malformedness in the same loop throws; skipping this one let
     * a parameter the document meant to declare go unvalidated.
     */
    public function rejectsANonObjectParametersEntry(): void
    {
        try {
            Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => [
                'parameters' => ['oops'],
                'responses' => ['200' => []],
            ]]]]);
            Assert::true(actual: false, message: 'Expected an invalid parameter');
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'OpenAPI parameter must be an object');
        }
    }

    public function pathLevelParametersApplyToEveryOperation(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/h' => [
            'parameters' => [
                ['name' => 'a', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string']],
                ['name' => 'b', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string']],
            ],
            'get' => ['responses' => ['200' => []]],
        ]]]);

        $result = $contract->validateRequest(new Request('GET', '/h'));

        Assert::same(
            array_map(static fn(Violation $violation): string => $violation->instancePath, $result->violations),
            ['a', 'b'],
        );
    }

    public function reportsExactParameterCompilationMessages(): void
    {
        $document = static fn(array $parameter): array => ['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => ['parameters' => [$parameter], 'responses' => ['200' => []]]]]];

        try {
            Contract::fromArray($document(['name' => 'q', 'in' => 'body', 'schema' => ['type' => 'string']]));
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'OpenAPI parameter must have a valid name and location');
        }

        try {
            Contract::fromArray($document(['name' => 'q', 'in' => 'query', 'schema' => ['string']]));
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'OpenAPI parameter schema must be an object');
        }

        try {
            Contract::fromArray($document(['name' => 'q', 'in' => 'query', 'schema' => [0 => ['type' => 'string'], 'x' => 1]]));
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'OpenAPI schema keys must be strings');
        }
    }

    public function rejectsPathParametersOutsideTheTemplate(): void
    {
        try {
            Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/api/league/standings' => ['get' => [
                'parameters' => [[
                    'name' => 'division',
                    'in' => 'path',
                    'required' => true,
                    'schema' => ['type' => 'string'],
                ]],
                'responses' => ['200' => []],
            ]]]]);
            Assert::true(actual: false, message: 'Expected invalid path parameter exception');
        } catch (InvalidContract $exception) {
            Assert::same(
                $exception->getMessage(),
                'Path parameter "division" is not present in template "/api/league/standings"',
            );
        }
    }

    public function requiresPathParametersToExplicitlyBeRequired(): void
    {
        foreach ([[], ['required' => false]] as $required) {
            try {
                Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/pets/{id}' => ['get' => [
                    'parameters' => [
                        ['name' => 'expand', 'in' => 'query', 'schema' => ['type' => 'string']],
                        [
                            'name' => 'id',
                            'in' => 'path',
                            ...$required,
                            'schema' => ['type' => 'string'],
                        ],
                    ],
                    'responses' => ['200' => []],
                ]]]]);
                Assert::true(actual: false, message: 'Expected required path parameter exception');
            } catch (InvalidContract $exception) {
                Assert::same(
                    $exception->getMessage(),
                    'Path parameter "id" in template "/pets/{id}" must declare required: true',
                );
            }
        }
    }

    public function requiresEveryTemplatePlaceholderToHaveAPathParameter(): void
    {
        try {
            Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/pets/{id}/{version}' => ['get' => [
                'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true]],
                'responses' => ['200' => []],
            ]]]]);
            Assert::true(actual: false, message: 'Expected missing path parameter exception');
        } catch (InvalidContract $exception) {
            Assert::same(
                $exception->getMessage(),
                'Path template "/pets/{id}/{version}" has no path parameter named "version"',
            );
        }
    }

    public function validatesTheEffectiveReferencedPathParameter(): void
    {
        $contract = Contract::fromArray([
            'openapi' => '3.1.0',
            'components' => ['parameters' => ['PetId' => [
                'name' => 'id',
                'in' => 'path',
                'required' => true,
                'schema' => ['type' => 'integer'],
            ]]],
            'paths' => ['/pets/{id}' => [
                'parameters' => [['$ref' => '#/components/parameters/PetId']],
                'get' => ['responses' => ['200' => []]],
            ]],
        ]);

        Assert::same($contract->operations()[0]->parameters[0]['name'], 'id');
        Assert::true($contract->operations()[0]->parameters[0]['required']);
    }

    public function compilesCookieFormParameters(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => [
            'parameters' => [['name' => 'session', 'in' => 'cookie', 'schema' => ['type' => 'string']]],
            'responses' => ['200' => []],
        ]]]]);

        Assert::same($contract->operations()[0]->parameters[0]['style'], 'form');
    }

    public function acceptsEmptyComponentsAndEmptyRequirementObjects(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'components' => [], 'paths' => ['/h' => ['get' => ['responses' => ['200' => []]]]]]);
        Assert::same(count($contract->operations()), 1);
        Assert::same($contract->securitySchemes(), []);

        $contract = Contract::fromArray([
            'openapi' => '3.1.0',
            'components' => ['securitySchemes' => ['api' => ['type' => 'mutualTLS']]],
            'security' => [[]],
            'paths' => ['/h' => ['get' => ['responses' => ['200' => []]]]],
        ]);
        Assert::same($contract->operations()[0]->security, [[]]);
        Assert::same($contract->securitySchemes(), ['api' => ['type' => 'mutualTLS']]);
    }

    public function rejectsListShapedSecurityMetadata(): void
    {
        $document = static fn(array $overrides): array => ['openapi' => '3.1.0', 'paths' => ['/h' => ['get' => ['responses' => ['200' => []]]]], ...$overrides];

        foreach ([
            ['components' => [['a']]],
            ['components' => ['securitySchemes' => ['api' => 'invalid']]],
            ['components' => ['securitySchemes' => ['' => ['type' => 'apiKey']]]],
            ['components' => ['securitySchemes' => ['api' => ['x']]]],
            ['components' => ['securitySchemes' => ['api' => ['type' => 'mutualTLS']]], 'security' => [['api' => [1]]]],
        ] as $overrides) {
            try {
                Contract::fromArray($document($overrides));
                Assert::true(actual: false);
            } catch (InvalidContract) {
                Assert::true(actual: true);
            }
        }

        try {
            Contract::fromArray($document(['components' => ['securitySchemes' => ['api']]]));
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'OpenAPI securitySchemes must be an object');
        }

        try {
            Contract::fromArray($document(['components' => ['securitySchemes' => ['api' => ['type' => 'mutualTLS']]], 'security' => [['x']]]));
            Assert::true(actual: false);
        } catch (InvalidContract $exception) {
            Assert::same($exception->getMessage(), 'OpenAPI security requirement must be an object');
        }
    }

    public function resolvesRequirementsAgainstEverySchemeAndKeepsAlternatives(): void
    {
        $contract = Contract::fromArray([
            'openapi' => '3.1.0',
            'components' => ['securitySchemes' => ['first' => ['type' => 'mutualTLS'], 'second' => ['type' => 'http', 'scheme' => 'basic']]],
            'security' => [['second' => ['read']], ['first' => []]],
            'paths' => ['/h' => ['get' => ['responses' => ['200' => []]]]],
        ]);

        Assert::same($contract->operations()[0]->security, [['second' => ['read']], ['first' => []]]);
    }

    public function rootAndPartialTemplatesDoNotLeakAcrossPaths(): void
    {
        $only = static function (string $path): Contract {
            preg_match_all('/\{([^{}]+)\}/', $path, $matches);
            $parameters = array_map(
                static fn(string $name): array => ['name' => $name, 'in' => 'path', 'required' => true],
                $matches[1] ?? [],
            );

            return Contract::fromArray(['openapi' => '3.1.0', 'paths' => [$path => [
                'parameters' => $parameters,
                'get' => ['responses' => ['200' => []]],
            ]]]);
        };

        Assert::null($only('/x')->match(new Request('GET', '/')));
        Assert::null($only('/')->match(new Request('GET', '/x')));
        Assert::null($only('/f/{id}.json')->match(new Request('GET', '/f/abc')));
        Assert::null($only('/{a}/x')->match(new Request('GET', '/1/y')));
    }

    /**
     * OpenAPI lets a placeholder share its segment with literals, and such a
     * path used to compile and then match nothing at all: the operation was
     * unreachable, and a request that literally equalled the template was
     * blamed for a missing parameter instead.
     */
    #[DataProvider('partialTemplateProvider')]
    public function matchesPartialPathTemplates(string $template, string $requestPath, ?array $expected): void
    {
        preg_match_all('/\{([^{}]+)\}/', $template, $matches);
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => [$template => [
            'parameters' => array_map(
                static fn(string $name): array => ['name' => $name, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                $matches[1] ?? [],
            ),
            'get' => ['responses' => ['200' => []]],
        ]]]);
        $matched = $contract->match(new Request('GET', $requestPath));

        if ($expected === null) {
            Assert::null($matched);

            return;
        }
        Assert::instanceOf($matched, MatchedOperation::class);
        Assert::same($matched->pathParameters, $expected);
    }

    /** @return iterable<string, array{string, string, null|array<string, string>}> */
    public static function partialTemplateProvider(): iterable
    {
        yield 'extension suffix' => ['/report.{format}', '/report.json', ['format' => 'json']];
        yield 'prefix in the segment' => ['/v{version}/items', '/v2/items', ['version' => '2']];
        yield 'two placeholders in one segment' => ['/{a}-{b}', '/x-y', ['a' => 'x', 'b' => 'y']];
        yield 'literal around a placeholder' => ['/f/pre{id}post', '/f/pre42post', ['id' => '42']];
        yield 'suffix does not match' => ['/report.{format}', '/report', null];
        yield 'literal does not match' => ['/v{version}/items', '/x2/items', null];
        yield 'placeholder needs at least one character' => ['/report.{format}', '/report.', null];
        yield 'an encoded slash stays inside the segment' => ['/report.{format}', '/report.a%2Fb', ['format' => 'a%2Fb']];
    }

    /**
     * A concrete path still wins over a template that also matches, whether
     * the placeholder spans the segment or shares it with a literal.
     */
    public function prefersAConcretePathOverAPartialTemplate(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => [
            '/report.{format}' => [
                'parameters' => [['name' => 'format', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                'get' => ['operationId' => 'report.byFormat', 'responses' => ['200' => []]],
            ],
            '/report.json' => ['get' => ['operationId' => 'report.json', 'responses' => ['200' => []]]],
        ]]);

        Assert::same($contract->requireMatch(new Request('GET', '/report.json'))->operation->key, 'report.json');
        Assert::same($contract->requireMatch(new Request('GET', '/report.csv'))->operation->key, 'report.byFormat');
    }

    public function prefersConcreteRoutesAndLongerTemplates(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => [
            '/pets/mine' => ['get' => ['operationId' => 'concrete', 'responses' => ['200' => []]]],
            '/pets/{identifier}' => [
                'parameters' => [['name' => 'identifier', 'in' => 'path', 'required' => true]],
                'get' => ['operationId' => 'templated', 'responses' => ['200' => []]],
            ],
        ]]);
        $matched = $contract->match(new Request('GET', '/pets/mine'));
        Assert::true($matched instanceof MatchedOperation);
        Assert::same($matched->operation->key, 'concrete');

        $short = [
            'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true]],
            'get' => ['operationId' => 'short', 'responses' => ['200' => []]],
        ];
        $long = [
            'parameters' => [['name' => 'store', 'in' => 'path', 'required' => true]],
            'get' => ['operationId' => 'long', 'responses' => ['200' => []]],
        ];
        foreach ([
            ['/pets/{id}' => $short, '/{store}/mine' => $long],
            ['/{store}/mine' => $long, '/pets/{id}' => $short],
        ] as $paths) {
            $matched = Contract::fromArray(['openapi' => '3.1.0', 'paths' => $paths])->match(new Request('GET', '/pets/mine'));
            Assert::true($matched instanceof MatchedOperation);
            Assert::same($matched->operation->key, 'long');
        }
    }

    public function rejectsAScalarYamlDocument(): void
    {
        $base = tempnam(sys_get_temp_dir(), 'openapi-');
        if ($base === false) {
            throw new \RuntimeException('Unable to allocate temporary file');
        }
        $path = $base . '.yaml';
        file_put_contents($path, '42');

        try {
            Expect::exception(InvalidContract::class);
            Contract::fromFile($path);
        } finally {
            unlink($path);
            unlink($base);
        }
    }

    public function breaksBaseIndexTiesByOperationKey(): void
    {
        $first = ['get' => ['operationId' => 'aaa', 'servers' => [['url' => 'https://h/q'], ['url' => 'https://h/a']], 'responses' => ['200' => []]]];
        $second = ['get' => ['operationId' => 'zzz', 'servers' => [['url' => 'https://h/q2'], ['url' => 'https://h']], 'responses' => ['200' => []]]];
        foreach ([
            ['/x' => $first, '/a/x' => $second],
            ['/a/x' => $second, '/x' => $first],
        ] as $paths) {
            $matched = Contract::fromArray(['openapi' => '3.1.0', 'paths' => $paths])->match(new Request('GET', 'https://h/a/x'));
            Assert::true($matched instanceof MatchedOperation);
            Assert::same($matched->operation->key, 'aaa');
        }
    }

    public function rejectsARequestPathLongerThanTheRoute(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.1.0', 'paths' => ['/a' => ['get' => ['responses' => ['200' => []]]]]]);

        Assert::null($contract->match(new Request('GET', '/a/b')));
    }

    public function lowerServerBaseIndexWinsTies(): void
    {
        $direct = ['get' => ['operationId' => 'direct', 'servers' => [['url' => 'https://h/a']], 'responses' => ['200' => []]]];
        $fallback = ['get' => ['operationId' => 'fallback', 'servers' => [['url' => 'https://h/q'], ['url' => 'https://h']], 'responses' => ['200' => []]]];
        foreach ([
            ['/x' => $direct, '/a/x' => $fallback],
            ['/a/x' => $fallback, '/x' => $direct],
        ] as $paths) {
            $matched = Contract::fromArray(['openapi' => '3.1.0', 'paths' => $paths])->match(new Request('GET', 'https://h/a/x'));
            Assert::true($matched instanceof MatchedOperation);
            Assert::same($matched->operation->key, 'direct');
        }
    }

    /** @param array<string, mixed> $schemas */
    #[DataProvider('nullableComponentProvider')]
    public function acceptsNullWhereverANullableComponentIsUsed(array $schemas, string $body, string $wrong): void
    {
        $content = ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Body']]]];
        $operation = ['requestBody' => $content, 'responses' => ['200' => $content]];
        $contract = Contract::fromArray(['openapi' => '3.0.3', 'components' => ['schemas' => $schemas], 'paths' => [
            '/a' => ['post' => $operation],
            '/b' => ['post' => $operation],
        ]]);
        $headers = ['Content-Type' => 'application/json'];

        foreach (['/a', '/b'] as $path) {
            Assert::true($contract->validateRequest(new ServerRequest('POST', $path, $headers, $body))->isValid());
            Assert::true($contract->validateResponse('POST ' . $path, new Response(200, $headers, $body))->isValid());
            Assert::false($contract->validateRequest(new ServerRequest('POST', $path, $headers, $wrong))->isValid());
            Assert::false($contract->validateResponse('POST ' . $path, new Response(200, $headers, $wrong))->isValid());
        }
    }

    public static function nullableComponentProvider(): iterable
    {
        $version = ['$ref' => '#/components/schemas/Version'];
        $list = ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['v' => $version]]];
        yield 'a shared scalar' => [
            ['Version' => ['type' => 'string', 'nullable' => true], 'Body' => ['type' => 'object', 'properties' => ['first' => $list, 'second' => $list]]],
            '{"first":[{"v":null}],"second":[{"v":null},{"v":"x"}]}',
            '{"second":[{"v":1}]}',
        ];
        yield 'a recursive object' => [
            ['Body' => ['type' => 'object', 'nullable' => true, 'properties' => ['next' => ['$ref' => '#/components/schemas/Body']]]],
            '{"next":{"next":null}}',
            '{"next":{"next":1}}',
        ];
        yield 'a component that is not nullable' => [
            ['Version' => ['type' => 'string'], 'Body' => ['type' => 'object', 'properties' => ['first' => $list, 'second' => $list]]],
            '{"second":[{"v":"x"}]}',
            '{"second":[{"v":null}]}',
        ];
    }
}
