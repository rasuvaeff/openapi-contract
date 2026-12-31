<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Tests;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Rasuvaeff\OpenApiContract\Contract;
use Rasuvaeff\OpenApiContract\Internal\Serialization\ParameterKind;
use Rasuvaeff\OpenApiContract\Internal\Validation\FormUrlencodedBodyDecoder;
use Rasuvaeff\OpenApiContract\Internal\Validation\MultipartBodyDecoder;
use Rasuvaeff\OpenApiContract\Internal\Validation\RequestValidator;
use Rasuvaeff\OpenApiContract\Internal\Validation\ResponseValidator;
use Rasuvaeff\OpenApiContract\Internal\Validation\SchemaBranches;
use Rasuvaeff\OpenApiContract\Internal\Validation\WireTypes;
use Rasuvaeff\OpenApiContract\SchemaDialect;
use Rasuvaeff\OpenApiContract\ValidationResult;
use Rasuvaeff\OpenApiContract\Violation;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(WireTypes::class)]
#[Covers(SchemaBranches::class)]
#[Covers(RequestValidator::class)]
#[Covers(ResponseValidator::class)]
#[Covers(FormUrlencodedBodyDecoder::class)]
#[Covers(MultipartBodyDecoder::class)]
final class WireTypesTest
{
    private const array INT = ['type' => 'integer'];

    private const array NULL = ['type' => 'null'];

    private const array INTS = ['type' => 'array', 'items' => self::INT];

    /** @param array<string, mixed> $schema */
    #[DataProvider('kindProvider')]
    public function aComposedSchemaIsAListOnlyWhenNothingElseIsAdmitted(array $schema, ParameterKind $kind): void
    {
        Assert::same(WireTypes::of($schema)->kind($schema), $kind);
    }

    public static function kindProvider(): iterable
    {
        yield 'its own type wins' => [['type' => 'object', 'anyOf' => [self::INTS]], ParameterKind::Object];
        yield 'nothing declared' => [[], ParameterKind::Scalar];
        yield 'a list or null' => [['anyOf' => [self::INTS, self::NULL]], ParameterKind::List];
        yield 'a list by allOf' => [['allOf' => [self::INTS]], ParameterKind::List];
        yield 'a list or a value' => [['oneOf' => [self::INTS, self::INT]], ParameterKind::Scalar];
        yield 'only null' => [['anyOf' => [self::NULL]], ParameterKind::Scalar];
        yield 'an object' => [['allOf' => [['type' => 'object']]], ParameterKind::Scalar];
        yield 'a list or an object' => [['anyOf' => [self::INTS, ['type' => 'object']]], ParameterKind::Scalar];
        yield 'a list by reference' => [['$ref' => '#/$defs/l', '$defs' => ['l' => self::INTS]], ParameterKind::List];
    }

    /** @param array<string, mixed> $schema */
    #[DataProvider('coercedProvider')]
    public function readsTextByEverySchemaThatApplies(string|array $value, array $schema, string $json): void
    {
        Assert::same(json_encode(WireTypes::of($schema)->coerce($value, $schema), JSON_PRESERVE_ZERO_FRACTION), $json);
    }

    public static function coercedProvider(): iterable
    {
        yield 'its own type' => ['true', ['type' => 'boolean'], 'true'];
        yield 'its own type is not widened' => ['5', ['type' => 'string', 'anyOf' => [self::INT]], '"5"'];
        yield 'a number stays one' => ['5', ['type' => 'number'], '5.0'];
        yield 'no type' => ['5', [], '"5"'];
        yield 'null of a union' => ['null', ['anyOf' => [self::INT, self::NULL]], 'null'];
        yield 'text of a union' => ['now', ['anyOf' => [self::INT, ['type' => 'string']]], '"now"'];
        yield 'the narrower reading' => ['5', ['anyOf' => [['type' => 'string'], self::INT]], '5'];
        yield 'items' => [['1', '2'], self::INTS, '[1,2]'];
        yield 'items of one own type' => [['1'], ['type' => 'array', 'items' => ['type' => 'number']], '[1.0]'];
        yield 'items of a union' => [['1', 'null'], ['type' => 'array', 'items' => ['anyOf' => [self::INT, self::NULL]]], '[1,null]'];
        yield 'items inside a union' => [['1'], ['anyOf' => [self::INTS, self::NULL]], '[1]'];
        yield 'items by position' => [['1', 'true', '3'], ['prefixItems' => [self::INT, ['type' => 'boolean']]], '[1,true,"3"]'];
        yield 'items by reference' => [['1'], ['items' => ['$ref' => '#/$defs/n'], '$defs' => ['n' => self::INT]], '[1]'];
        yield 'items of true' => [['1'], ['type' => 'array', 'items' => true], '["1"]'];
        yield 'members' => [['a' => '1', 'b' => '2', 'x-c' => '3', 'd' => ['4'], 'e' => '5'], ['properties' => ['a' => self::INT, 'b' => []], 'patternProperties' => ['^x-' => self::INT]], '{"a":1,"b":"2","x-c":3,"e":"5"}'];
        yield 'additional members' => [['a' => '1', 'b' => '2'], ['properties' => ['a' => ['type' => 'string']], 'additionalProperties' => self::INT], '{"a":"1","b":2}'];
        yield 'both of allOf' => [['a' => '1'], ['allOf' => [['properties' => ['a' => ['type' => ['integer', 'string']]]], ['properties' => ['a' => ['type' => ['string', 'boolean']]]]]], '{"a":"1"}'];
        yield 'no members' => [['a' => '1'], ['additionalProperties' => false], '{"a":"1"}'];
    }

    #[DataProvider('messageProvider')]
    public function everyPlaceReadsAnOptionalIntegerAndAnOptionalList(string $text, bool $integer, bool $integers): void
    {
        foreach ([[self::INT, $integer], [self::INTS, $integers]] as [$schema, $valid]) {
            $schema = ['anyOf' => [$schema, self::NULL]];
            $wire = rawurlencode($text);
            $contract = $this->contract($schema);

            Assert::same($this->failures($contract->validateRequest(new ServerRequest('GET', '/q?v=' . $wire))), $valid ? [] : ['request.parameter.schema']);
            Assert::same($this->failures($contract->validateRequest(new ServerRequest('GET', '/p/' . $wire))), $valid ? [] : ['request.parameter.schema']);
            Assert::same($this->failures($contract->validateResponse('GET /q', new Response(200, ['X-V' => $text]))), $valid ? [] : ['response.header.schema']);
            Assert::same($this->failures($contract->validateRequest(new ServerRequest('POST', '/form', ['Content-Type' => 'application/x-www-form-urlencoded'], 'v=' . $wire))), $valid ? [] : ['request.body.schema']);
            Assert::same($this->failures($contract->validateRequest(new ServerRequest('POST', '/parts', ['Content-Type' => 'multipart/form-data; boundary=b'], self::part($text)))), $valid ? [] : ['request.body.schema']);
        }
    }

    public static function messageProvider(): iterable
    {
        yield 'a number' => ['5', true, true];
        yield 'a word' => ['five', false, false];
        yield 'null' => ['null', true, false];
    }

    public function aListInsideAUnionIsReadFromSeveralValues(): void
    {
        $contract = $this->contract(['anyOf' => [self::INTS, self::NULL]]);

        Assert::same($this->failures($contract->validateRequest(new ServerRequest('GET', '/q?v=1&v=2'))), []);
        Assert::same($this->failures($contract->validateRequest(new ServerRequest('GET', '/q?v=1&v=x'))), ['request.parameter.schema']);
        Assert::same($this->failures($contract->validateResponse('GET /q', new Response(200, ['X-V' => '1, 2']))), []);
        Assert::same($this->failures($contract->validateRequest(new ServerRequest('POST', '/form', ['Content-Type' => 'application/x-www-form-urlencoded'], 'v=1&v=2'))), []);
        Assert::same($this->failures($contract->validateRequest(new ServerRequest('POST', '/parts', ['Content-Type' => 'multipart/form-data; boundary=b'], self::part('1', '2')))), []);
    }

    public function aPartHeaderIsReadThroughAUnion(): void
    {
        $contract = $this->contract(self::INT, ['v' => ['headers' => ['X-H' => ['schema' => ['anyOf' => [self::INT, self::NULL]]]]]]);
        $request = static fn(string $value): ServerRequest => new ServerRequest('POST', '/parts', ['Content-Type' => 'multipart/form-data; boundary=b'], "--b\r\nContent-Disposition: form-data; name=\"v\"\r\nX-H: {$value}\r\n\r\n1\r\n--b--\r\n");

        Assert::same($this->failures($contract->validateRequest($request('5'))), []);
        Assert::same($this->failures($contract->validateRequest($request('x'))), ['request.body.decode']);
    }

    /** @param array<string, mixed> $media */
    #[DataProvider('positionalProvider')]
    public function aPartReadByPositionFollowsTheReferencesOfItsSchema(array $media): void
    {
        $body = "--b\r\n\r\n1\r\n--b\r\n\r\nnull\r\n--b--\r\n";

        Assert::same((new MultipartBodyDecoder())->decodeList($body, 'multipart/mixed; boundary=b', $media, SchemaDialect::OpenApi32), [1, null]);
    }

    public static function positionalProvider(): iterable
    {
        $member = ['anyOf' => [['$ref' => '#/$defs/n'], self::NULL]];
        $definitions = ['$defs' => ['n' => self::INT]];

        yield 'schema' => [['schema' => ['type' => 'array', 'items' => $member] + $definitions]];
        yield 'itemSchema' => [['itemSchema' => $member + $definitions]];
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $encoding
     */
    private function contract(array $schema, array $encoding = []): Contract
    {
        $responses = ['200' => ['description' => 'ok', 'headers' => ['X-V' => ['schema' => $schema]]]];
        $body = static fn(string $type, array $media): array => ['responses' => $responses, 'requestBody' => ['content' => [$type => $media + ['schema' => ['type' => 'object', 'properties' => ['v' => $schema]]]]]];

        return Contract::fromArray(['openapi' => '3.1.0', 'paths' => [
            '/q' => ['get' => ['responses' => $responses, 'parameters' => [['name' => 'v', 'in' => 'query', 'schema' => $schema]]]],
            '/p/{v}' => ['get' => ['responses' => $responses, 'parameters' => [['name' => 'v', 'in' => 'path', 'required' => true, 'schema' => $schema]]]],
            '/form' => ['post' => $body('application/x-www-form-urlencoded', [])],
            '/parts' => ['post' => $body('multipart/form-data', $encoding === [] ? [] : ['encoding' => $encoding])],
        ]]);
    }

    private static function part(string ...$values): string
    {
        return implode('', array_map(static fn(string $value): string => "--b\r\nContent-Disposition: form-data; name=\"v\"\r\n\r\n{$value}\r\n", $values)) . "--b--\r\n";
    }

    /** @return list<string> */
    private function failures(ValidationResult $result): array
    {
        return array_values(array_unique(array_map(static fn(Violation $violation): string => $violation->code, $result->violations)));
    }
}
