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
use Rasuvaeff\OpenApiContract\Internal\Compilation\ParameterCompiler;
use Rasuvaeff\OpenApiContract\Internal\Compilation\SchemaShape;
use Rasuvaeff\OpenApiContract\Internal\Compilation\SecurityRequirementCompiler;
use Rasuvaeff\OpenApiContract\Internal\Compilation\ServerCompiler;
use Rasuvaeff\OpenApiContract\InvalidContract;
use Rasuvaeff\OpenApiContract\Operation;
use Rasuvaeff\OpenApiContract\Tests\Support\Refusal;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(DocumentCompiler::class)]
#[Covers(DeclaredShape::class)]
#[Covers(MessageCompiler::class)]
#[Covers(OperationCompiler::class)]
#[Covers(ParameterCompiler::class)]
#[Covers(SchemaShape::class)]
#[Covers(SecurityRequirementCompiler::class)]
#[Covers(ServerCompiler::class)]
#[Covers(Operation::class)]
final class OperationAnnotationsTest
{
    private const array OK = ['200' => ['description' => 'ok']];

    public function anOperationCarriesItsDeprecationAndExtensions(): void
    {
        $raw = [
            'deprecated' => true,
            'x-sunset' => '2027-01-01',
            'x-note' => ['$ref' => '#/components/schemas/Absent'],
            'responses' => self::OK,
        ];
        $contract = Contract::fromArray([
            'openapi' => '3.1.0',
            'paths' => ['/a' => ['x-path' => 1, 'get' => $raw]],
            'webhooks' => ['ping' => ['x-path' => 1, 'post' => $raw]],
        ]);

        foreach ([$contract->operations()[0], $contract->webhooks()['ping'][0]] as $operation) {
            Assert::true($operation->deprecated);
            Assert::same($operation->extensions, ['x-sunset' => '2027-01-01', 'x-note' => ['$ref' => '#/components/schemas/Absent']]);
        }
    }

    #[DataProvider('undeprecatedProvider')]
    public function anythingButTrueIsNotDeprecated(array $fields): void
    {
        $operation = $this->contract('3.1.0', $fields + ['responses' => self::OK])->operations()[0];

        Assert::false($operation->deprecated);
        Assert::same($operation->extensions, []);
    }

    public static function undeprecatedProvider(): iterable
    {
        yield 'absent' => [[]];
        yield 'false' => [['deprecated' => false]];
        yield 'a string' => [['deprecated' => 'true']];
        yield 'null' => [['deprecated' => null]];
    }

    public function aParameterCarriesItsDeprecationWhenItIsABoolean(): void
    {
        $parameter = static fn(string $name, array $fields): array => ['name' => $name, 'in' => 'query', 'schema' => []] + $fields;
        $parameters = $this->contract('3.2.0', ['responses' => self::OK, 'parameters' => [
            $parameter('a', ['deprecated' => true]),
            $parameter('b', ['deprecated' => false]),
            $parameter('c', ['deprecated' => 'yes']),
            $parameter('d', []),
        ]])->operations()[0]->parameters;

        Assert::same(array_map(static fn(array $compiled): mixed => $compiled['deprecated'] ?? null, $parameters), [true, false, null, null]);
        Assert::same(array_map(static fn(array $compiled): bool => array_key_exists('deprecated', $compiled), $parameters), [true, true, false, false]);

        $whole = $this->contract('3.2.0', ['responses' => self::OK, 'parameters' => [
            ['name' => 'q', 'in' => 'querystring', 'deprecated' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
        ]])->operations()[0]->parameters[0];
        Assert::true($whole['deprecated'] ?? null);
    }

    #[DataProvider('optionalResponsesProvider')]
    public function anOperationWithoutResponsesDeclaresNoStatus(string $version): void
    {
        $contract = Contract::fromArray([
            'openapi' => $version,
            'paths' => ['/a' => ['get' => ['operationId' => 'a', 'parameters' => [['name' => 'q', 'in' => 'query', 'required' => true, 'schema' => []]]]]],
            'webhooks' => ['ping' => ['post' => ['operationId' => 'ping']]],
        ]);

        Assert::same($contract->operation('a')->responses, []);
        Assert::null($contract->operation('a')->responseFor(200));
        Assert::true($contract->validateRequest(new ServerRequest('GET', '/a?q=1'))->isValid());
        Assert::same($contract->validateRequest(new ServerRequest('GET', '/a'))->violations[0]->code, 'request.parameter.missing');
        Assert::same($contract->validateResponse('a', new Response(200))->violations[0]->code, 'response.status.mismatch');
        Assert::same($contract->webhooks()['ping'][0]->responses, []);
    }

    public static function optionalResponsesProvider(): iterable
    {
        yield '3.1' => ['3.1.0'];
        yield '3.2' => ['3.2.0'];
    }

    #[DataProvider('refusedResponsesProvider')]
    public function refusesResponsesThatDeclareNothing(string $version, array $operation, string $message): void
    {
        Assert::same(Refusal::of(fn() => $this->contract($version, $operation)), [InvalidContract::class, $message]);
    }

    public static function refusedResponsesProvider(): iterable
    {
        foreach (['3.0.3', '3.1.0', '3.2.0'] as $version) {
            yield $version . ' null' => [$version, ['responses' => null], 'Operation responses must be an object'];
            yield $version . ' empty' => [$version, ['responses' => []], 'Operation responses must be an object'];
            yield $version . ' extensions only' => [$version, ['responses' => ['x-note' => 'n']], 'Responses of operation GET /a must declare at least one response'];
        }
        yield '3.0.3 absent' => ['3.0.3', [], 'Operation responses must be an object'];
    }

    public function anExtensionOfTheResponsesIsNotAResponse(): void
    {
        $operation = $this->contract('3.0.3', ['responses' => ['x-note' => 'n', 'x-map' => ['a' => 1]] + self::OK])->operations()[0];

        Assert::same($operation->responses, self::OK);
    }

    /** @param array<string, mixed> $operation */
    private function contract(string $version, array $operation): Contract
    {
        return Contract::fromArray(['openapi' => $version, 'paths' => ['/a' => ['get' => $operation]]]);
    }
}
