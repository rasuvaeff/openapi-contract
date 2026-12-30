<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Tests;

use Nyholm\Psr7\ServerRequest;
use Rasuvaeff\OpenApiContract\Contract;
use Rasuvaeff\OpenApiContract\Internal\Compilation\QueryStringParameter;
use Rasuvaeff\OpenApiContract\Internal\Validation\DeepObjectDecoder;
use Rasuvaeff\OpenApiContract\Internal\Validation\FormUrlencodedBodyDecoder;
use Rasuvaeff\OpenApiContract\Internal\Validation\RequestValidator;
use Rasuvaeff\OpenApiContract\Internal\Validation\SchemaBranches;
use Rasuvaeff\OpenApiContract\Violation;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(DeepObjectDecoder::class)]
#[Covers(SchemaBranches::class)]
#[Covers(RequestValidator::class)]
#[Covers(FormUrlencodedBodyDecoder::class)]
#[Covers(QueryStringParameter::class)]
final class DeepObjectRequestTest
{
    private const array INT = ['type' => 'integer'];

    private const array DEEP = ['style' => 'deepObject', 'explode' => true];

    /**
     * The components a document shares: `Leaf` is used on several branches
     * and deep enough to become a `$defs` member, `Node` contains itself, and
     * the branches of `Pet` are deferred at any depth by the discriminator.
     */
    private const array COMPONENTS = ['schemas' => [
        'Leaf' => ['type' => 'object', 'additionalProperties' => false, 'properties' => ['n' => self::INT, 'on' => ['type' => 'boolean']]],
        'Node' => ['type' => 'object', 'additionalProperties' => false, 'properties' => ['n' => self::INT, 'next' => ['$ref' => '#/components/schemas/Node']]],
        'Cat' => ['type' => 'object', 'required' => ['kind', 'lives'], 'properties' => ['kind' => ['type' => 'string'], 'lives' => self::INT]],
        'Dog' => ['type' => 'object', 'required' => ['kind', 'good'], 'properties' => ['kind' => ['type' => 'string'], 'good' => ['type' => 'boolean']]],
        'Value' => ['type' => 'object', 'additionalProperties' => false, 'properties' => [
            'a' => ['type' => 'object', 'properties' => ['x' => ['$ref' => '#/components/schemas/Leaf'], 'y' => ['type' => 'object', 'properties' => ['z' => ['$ref' => '#/components/schemas/Leaf']]]]],
            'items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Leaf']],
            'node' => ['$ref' => '#/components/schemas/Node'],
            'pet' => ['oneOf' => [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Dog']], 'discriminator' => ['propertyName' => 'kind']],
            'when' => ['anyOf' => [self::INT, ['type' => 'object', 'additionalProperties' => false, 'properties' => ['gte' => self::INT]]]],
        ]],
    ]];

    /** @param list<string> $expected the violation codes */
    #[DataProvider('valueProvider')]
    public function judgesTheSameValueInAQueryAndInAForm(string $wire, array $expected): void
    {
        foreach (['3.0.3', '3.1.0', '3.2.0'] as $version) {
            $value = ['$ref' => '#/components/schemas/Value'];
            $contract = self::contract($version, [
                'get' => ['parameters' => [['name' => 'f', 'in' => 'query', 'schema' => $value] + self::DEEP]],
                'post' => ['requestBody' => ['content' => ['application/x-www-form-urlencoded' => [
                    'schema' => ['type' => 'object', 'additionalProperties' => false, 'properties' => ['f' => $value]],
                    'encoding' => ['f' => self::DEEP],
                ]]]],
            ]);

            Assert::same(self::codes($contract, new ServerRequest('GET', '/a?' . $wire)), $expected === [] ? [] : ['request.parameter.' . $expected[0]]);
            Assert::same(self::codes($contract, self::form($wire)), $expected === [] ? [] : ['request.body.' . $expected[1]]);
        }
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function valueProvider(): iterable
    {
        $schema = ['schema', 'schema'];

        yield 'a shared component at the third level' => ['f[a][x][n]=1&f[a][x][on]=true', []];
        yield 'a wrong leaf at the third level' => ['f[a][x][n]=q', $schema];
        yield 'a shared component at the fourth level' => ['f[a][y][z][n]=1', []];
        yield 'a wrong leaf at the fourth level' => ['f[a][y][z][n]=q', $schema];
        yield 'an undeclared leaf' => ['f[a][y][z][no]=1', $schema];
        yield 'a list of components, appended' => ['f[items][][n]=1&f[items][][n]=2', []];
        yield 'a list of components, indexed' => ['f[items][0][n]=1&f[items][0][on]=false&f[items][1][n]=2', []];
        yield 'a list with a gap' => ['f[items][0][n]=1&f[items][2][n]=2', $schema];
        yield 'a wrong leaf in a list' => ['f[items][0][n]=1&f[items][1][n]=q', $schema];
        yield 'a recursive component' => ['f[node][n]=1&f[node][next][next][next][n]=2', []];
        yield 'a wrong leaf in a recursive component' => ['f[node][next][next][next][n]=q', $schema];
        yield 'one branch of a discriminated union' => ['f[pet][kind]=Cat&f[pet][lives]=9', []];
        yield 'the other branch' => ['f[pet][kind]=Dog&f[pet][good]=true', []];
        yield 'a wrong leaf of a branch' => ['f[pet][kind]=Cat&f[pet][lives]=many', $schema];
        yield 'a union given a value' => ['f[when]=5', []];
        yield 'a union given members' => ['f[when][gte]=5', []];
        yield 'a union given a wrong member' => ['f[when][gte]=x', $schema];
        yield 'a plus is a space' => ['f[pet][kind]=a+b&f[pet][lives]=1', []];
        yield 'the bare name of an object' => ['f=1', $schema];
        yield 'a repeated member' => ['f[node][n]=1&f[node][n]=2', ['duplicate', 'decode']];
        yield 'a value and a container' => ['f[when]=1&f[when][gte]=2', ['serialization', 'decode']];
        yield 'an unclosed bracket' => ['f[a=1', ['serialization', 'decode']];
    }

    public function readsAParameterThatIsAList(): void
    {
        $contract = self::contract('3.0.3', ['get' => ['parameters' => [
            ['name' => 'expand', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 3]]] + self::DEEP,
        ]]]);

        Assert::same(self::codes($contract, new ServerRequest('GET', '/a?expand[]=a&expand[]=0')), []);
        Assert::same(self::codes($contract, new ServerRequest('GET', '/a?expand%5B0%5D=a')), []);
        Assert::same(self::codes($contract, new ServerRequest('GET', '/a?expand[]=long')), ['request.parameter.schema']);
        Assert::same(self::codes($contract, new ServerRequest('GET', '/a?expand=a')), ['request.parameter.schema']);
        Assert::same(self::codes($contract, new ServerRequest('GET', '/a?expanded[]=a')), ['request.parameter.missing']);
    }

    /** An open exploded object takes every pair no sibling declares, and a sibling's brackets are the sibling's. */
    public function leavesTheBracketsOfASiblingOutOfAnOpenObject(): void
    {
        $open = ['name' => 'o', 'in' => 'query', 'schema' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'maxLength' => 1]]];
        $contract = self::contract('3.1.0', ['get' => ['parameters' => [
            $open,
            ['name' => 'f', 'in' => 'query', 'schema' => ['type' => 'object']] + self::DEEP,
            ['name' => 'plain', 'in' => 'query', 'schema' => ['type' => 'string']],
            ['name' => 'X-Trace', 'in' => 'header', 'schema' => ['type' => 'string']],
        ]]]);

        Assert::same(self::codes($contract, new ServerRequest('GET', '/a?f[a]=long&plain=long&n=1')), []);
        Assert::same(self::codes($contract, new ServerRequest('GET', '/a?plain[a]=long')), ['request.parameter.schema']);
        Assert::same(self::codes($contract, new ServerRequest('GET', '/a?X-Trace=long')), ['request.parameter.schema']);
    }

    public function readsTheOtherPropertiesOfAFormAsBefore(): void
    {
        $contract = self::contract('3.0.3', ['post' => ['requestBody' => ['content' => ['application/x-www-form-urlencoded' => [
            'schema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['n'], 'properties' => [
                'n' => self::INT,
                'f' => ['type' => 'object', 'additionalProperties' => self::INT],
                'last' => self::INT,
            ]],
            'encoding' => ['f' => self::DEEP + ['contentType' => 'application/json']],
        ]]]]]);

        Assert::same(self::codes($contract, self::form('n=1')), []);
        Assert::same(self::codes($contract, self::form('n=1&f[a]=2&last=3')), []);
        Assert::same(self::codes($contract, self::form('n=1&f[a]=x')), ['request.body.schema']);
        Assert::same(self::codes($contract, self::form('n=1&fa=2')), ['request.body.schema']);
        Assert::same(self::codes($contract, self::form('n[a]=1')), ['request.body.schema']);
    }

    public function readsAWholeQueryStringWithTheStyle(): void
    {
        $contract = self::contract('3.2.0', ['get' => ['parameters' => [['name' => 'q', 'in' => 'querystring', 'content' => ['application/x-www-form-urlencoded' => [
            'schema' => ['type' => 'object', 'properties' => ['f' => ['type' => 'object', 'properties' => ['n' => self::INT]]]],
            'encoding' => ['f' => self::DEEP],
        ]]]]]]);

        Assert::same(self::codes($contract, new ServerRequest('GET', '/a?f[n]=1')), []);
        Assert::same(self::codes($contract, new ServerRequest('GET', '/a?f[n]=x')), ['request.parameter.schema']);
    }

    /** @param array<string, array<string, mixed>> $operations */
    private static function contract(string $version, array $operations): Contract
    {
        return Contract::fromArray([
            'openapi' => $version,
            'info' => ['title' => 'deep', 'version' => '1'],
            'paths' => ['/a' => array_map(static fn(array $operation): array => $operation + ['responses' => ['200' => ['description' => 'ok']]], $operations)],
            'components' => self::COMPONENTS,
        ]);
    }

    private static function form(string $body): ServerRequest
    {
        return new ServerRequest('POST', '/a', ['Content-Type' => 'application/x-www-form-urlencoded'], $body);
    }

    /** @return list<string> the distinct codes: a union reports a leaf per branch */
    private static function codes(Contract $contract, ServerRequest $request): array
    {
        return array_values(array_unique(array_map(static fn(Violation $violation): string => $violation->code, $contract->validateRequest($request)->violations)));
    }
}
