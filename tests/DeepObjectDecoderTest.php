<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Tests;

use Rasuvaeff\OpenApiContract\Internal\Serialization\DuplicateParameterValue;
use Rasuvaeff\OpenApiContract\Internal\Validation\DeepObjectDecoder;
use Rasuvaeff\OpenApiContract\Internal\Validation\SchemaBranches;
use Rasuvaeff\OpenApiContract\InvalidContract;
use Rasuvaeff\OpenApiContract\Tests\Support\DeepObjectGenerators;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(DeepObjectDecoder::class)]
#[Covers(SchemaBranches::class)]
final class DeepObjectDecoderTest
{
    private const array INT = ['type' => 'integer'];

    private const array STR = ['type' => 'string'];

    /**
     * @param array<string, mixed> $schema
     * @param array{string, mixed} $expected `['ok', JSON]` or `[exception class, message]`
     */
    #[DataProvider('wireProvider')]
    #[DataProvider('schemaProvider')]
    #[DataProvider('referenceProvider')]
    public function decodesOrRefusesWithTheReasonItGives(string $wire, array $schema, array $expected): void
    {
        try {
            $actual = ['ok', json_encode((new DeepObjectDecoder())->decode('f', $wire, $schema, $schema), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)];
        } catch (\Throwable $exception) {
            $actual = [$exception::class, $exception->getMessage()];
        }

        Assert::same($actual, $expected);
    }

    /** @return iterable<string, array{string, array<string, mixed>, array{string, string}}> */
    public static function wireProvider(): iterable
    {
        $duplicate = [DuplicateParameterValue::class, 'Parameter "f" occurs more than once'];
        $both = [\InvalidArgumentException::class, 'Parameter "f" is both a value and a container'];
        $malformed = [\InvalidArgumentException::class, 'Parameter "f" has malformed brackets'];

        yield 'the bare name' => ['f=x', [], ['ok', '"x"']];
        yield 'the bare name without a value' => ['f', [], ['ok', '""']];
        yield 'one member' => ['f%5Ba%5D=1', [], ['ok', '{"a":"1"}']];
        yield 'raw brackets' => ['f[a]=1', [], ['ok', '{"a":"1"}']];
        yield 'lower-case escapes' => ['f%5ba%5d=1', [], ['ok', '{"a":"1"}']];
        yield 'an equals sign in the value' => ['f[a]=x=y', [], ['ok', '{"a":"x=y"}']];
        yield 'an escaped member name and value' => ['f[a%20b]=c%26d', [], ['ok', '{"a b":"c&d"}']];
        yield 'nested members' => ['f[a][b]=1&f[a][c]=2&f[d]=3', [], ['ok', '{"a":{"b":"1","c":"2"},"d":"3"}']];
        yield 'appended items' => ['f[]=a&f[]=b', [], ['ok', '["a","b"]']];
        yield 'indexed items' => ['f[0]=a&f[1]=b', [], ['ok', '["a","b"]']];
        yield 'indexed items out of order' => ['f[1]=b&f[0]=a', [], ['ok', '["a","b"]']];
        yield 'an item appended after an index' => ['f[0]=a&f[]=b', [], ['ok', '["a","b"]']];
        yield 'indices with a gap are members' => ['f[0]=a&f[2]=b', [], ['ok', '{"0":"a","2":"b"}']];
        yield 'an index with a leading zero is a member' => ['f[00]=a', [], ['ok', '{"00":"a"}']];
        yield 'an index beside a name' => ['f[0]=a&f[k]=b', [], ['ok', '{"0":"a","k":"b"}']];
        yield 'every append opens its own item' => ['f[][a]=1&f[][a]=2', [], ['ok', '[{"a":"1"},{"a":"2"}]']];
        yield 'an indexed item of members' => ['f[0][a]=1&f[0][b]=2', [], ['ok', '[{"a":"1","b":"2"}]']];
        yield 'a list below a member' => ['f[a][]=1&f[a][]=2', [], ['ok', '{"a":["1","2"]}']];
        yield 'a member called zero' => ['f[a]=0', [], ['ok', '{"a":"0"}']];

        yield 'the bare name twice' => ['f=1&f=1', [], $duplicate];
        yield 'a member twice' => ['f[a]=1&f[a]=2', [], $duplicate];
        yield 'an empty value twice' => ['f[a]=&f[a]=', [], $duplicate];
        yield 'an index given again' => ['f[]=a&f[0]=b', [], $duplicate];
        yield 'a value, then members' => ['f=1&f[a]=2', [], $both];
        yield 'members, then a value' => ['f[a][b]=2&f[a]=1', [], $both];
        yield 'an unclosed bracket' => ['f[a=1', [], $malformed];
        yield 'an unopened bracket' => ['f[a]b]=1', [], $malformed];
        yield 'text after the brackets' => ['f[a]b=1', [], $malformed];
        yield 'text between the brackets' => ['f[a]b[c]=1', [], $malformed];
        yield 'a line feed after the brackets' => ['f[a]%0A=1', [], $malformed];
        yield 'a bracket inside a bracket' => ['f[a[b]]=1', [], $malformed];

        yield 'as deep as a JSON body' => ['f' . str_repeat('[a]', 64) . '=1', [], ['ok', str_repeat('{"a":', 64) . '"1"' . str_repeat('}', 64)]];
        yield 'one level deeper' => ['f' . str_repeat('[a]', 65) . '=1', [], [\InvalidArgumentException::class, 'Parameter "f" is nested deeper than 64 levels']];
    }

    /** @return iterable<string, array{string, array<string, mixed>, array{string, string}}> */
    public static function schemaProvider(): iterable
    {
        $object = static fn(array $properties, array $more = []): array => ['type' => 'object', 'properties' => $properties] + $more;
        $list = static fn(array $items): array => ['type' => 'array', 'items' => $items];

        yield 'typed members at every level' => ['f[a]=1&f[n][b]=true&f[n][c]=1.5', $object(['a' => self::INT, 'n' => $object(['b' => ['type' => 'boolean'], 'c' => ['type' => 'number']])]), ['ok', '{"a":1,"n":{"b":true,"c":1.5}}']];
        yield 'a member that is not declared' => ['f[z]=1', $object(['a' => self::INT]), ['ok', '{"z":"1"}']];
        yield 'a member read by additionalProperties' => ['f[a]=1&f[z]=1', $object(['a' => self::STR], ['additionalProperties' => self::INT]), ['ok', '{"a":"1","z":1}']];
        yield 'a member read by patternProperties' => ['f[x1]=1&f[y]=1', $object([], ['patternProperties' => ['^x' => self::INT], 'additionalProperties' => ['type' => 'boolean']]), ['ok', '{"x1":1,"y":"1"}']];
        yield 'a declared member a pattern also matches' => ['f[x]=1', $object(['x' => ['type' => ['integer', 'string']]], ['patternProperties' => ['x' => self::STR]]), ['ok', '{"x":"1"}']];
        yield 'a boolean member schema' => ['f[a]=1', $object(['a' => false], ['additionalProperties' => self::INT]), ['ok', '{"a":"1"}']];
        yield 'typed items' => ['f[]=1&f[]=2', $list(self::INT), ['ok', '[1,2]']];
        yield 'tuple items' => ['f[]=1&f[]=2', ['type' => 'array', 'prefixItems' => [self::INT], 'items' => self::STR], ['ok', '[1,"2"]']];
        yield 'typed members of items' => ['f[0][q]=2', $list($object(['q' => self::INT])), ['ok', '[{"q":2}]']];

        yield 'an object whose members are numbered' => ['f[0]=x&f[1]=y', ['type' => 'object'], ['ok', '{"0":"x","1":"y"}']];
        yield 'an object member called by a number' => ['f[0]=5', $object(['0' => self::INT]), ['ok', '{"0":5}']];
        yield 'an object or a list, given a list' => ['f[0]=x', ['type' => ['object', 'array']], ['ok', '["x"]']];
        yield 'a list given members' => ['f[a]=x', $list(self::STR), ['ok', '{"a":"x"}']];
        yield 'a scalar given items' => ['f[]=x', self::INT, ['ok', '["x"]']];
        yield 'an object given a value' => ['f=5', ['type' => 'object'], ['ok', '"5"']];

        $created = ['anyOf' => [$object(['gte' => self::INT]), self::INT]];
        yield 'a union given a value' => ['f=5', $created, ['ok', '5']];
        yield 'a union given members' => ['f[gte]=5', $created, ['ok', '{"gte":5}']];
        yield 'oneOf reads as anyOf' => ['f[gte]=5', ['oneOf' => $created['anyOf']], ['ok', '{"gte":5}']];
        yield 'a union given an empty value' => ['f=', ['anyOf' => [self::INT, ['type' => 'string', 'enum' => ['']]]], ['ok', '""']];
        yield 'a union given items' => ['f[]=5', ['anyOf' => [self::STR, $list(self::INT)]], ['ok', '[5]']];
        yield 'a branch of another shape says nothing about a member' => ['f[a]=5', ['anyOf' => [$object(['a' => self::INT]), ['type' => 'array', 'properties' => ['a' => ['type' => 'boolean']]]]], ['ok', '{"a":5}']];
        yield 'a branch of another shape says nothing about an item' => ['f[]=5', ['anyOf' => [$list(self::INT), ['type' => 'object', 'items' => self::STR]]], ['ok', '[5]']];
        yield 'an untyped branch still names members' => ['f[a]=5', ['type' => 'object', 'anyOf' => [['properties' => ['a' => self::INT]], ['required' => ['b']]]], ['ok', '{"a":5}']];
        yield 'an empty branch says nothing' => ['f=5', ['anyOf' => [self::INT, []]], ['ok', '5']];
        yield 'an empty union says nothing' => ['f=5', ['type' => 'integer', 'anyOf' => [[], []]], ['ok', '5']];
        yield 'a type beside a union narrows it' => ['f=5', ['type' => 'string', 'anyOf' => [self::INT, self::STR]], ['ok', '"5"']];
        yield 'members of several branches' => ['f[a]=5&f[b]=true', ['anyOf' => [$object(['a' => self::INT]), $object(['b' => ['type' => 'boolean']])]], ['ok', '{"a":5,"b":true}']];

        yield 'a branch of several types' => ['f=5', ['anyOf' => [['type' => 'boolean'], ['type' => ['string', 'integer']]]], ['ok', '5']];
        yield 'a boolean branch says nothing' => ['f[a]=5', ['anyOf' => [true, $object(['a' => self::INT])], 'allOf' => [true]], ['ok', '{"a":5}']];
        yield 'a nullable number' => ['f[a]=null&f[b]=1.5', $object(['a' => ['type' => ['number', 'null']], 'b' => ['type' => ['null', 'number']]]), ['ok', '{"a":null,"b":1.5}']];

        yield 'allOf narrows the type' => ['f=5', ['allOf' => [['type' => ['integer', 'string']], self::STR]], ['ok', '"5"']];
        yield 'an integer is a number to allOf' => ['f=5', ['allOf' => [['type' => 'number'], self::INT]], ['ok', '5']];
        yield 'a number that is not an integer' => ['f=5.5', ['allOf' => [['type' => 'number'], ['minimum' => 1]]], ['ok', '5.5']];
        yield 'allOf adds members' => ['f[a]=5&f[b]=6', ['allOf' => [$object(['a' => self::INT]), $object(['b' => self::INT])]], ['ok', '{"a":5,"b":6}']];
        yield 'a member two schemas describe' => ['f[a]=5', ['properties' => ['a' => ['type' => ['integer', 'string']]], 'allOf' => [['properties' => ['a' => self::STR]]]], ['ok', '{"a":"5"}']];

        yield 'a member two schemas describe the same way' => ['f[a]=5', ['properties' => ['a' => self::INT], 'allOf' => [['properties' => ['a' => ['minimum' => 1]]]]], ['ok', '{"a":5}']];

        yield 'a member schema that cannot be read' => ['f[a]=5', $object(['a' => 5]), [InvalidContract::class, 'Schema must be an object']];
    }

    /** @return iterable<string, array{string, array<string, mixed>, array{string, string}}> */
    public static function referenceProvider(): iterable
    {
        $defs = ['$defs' => [
            'Node' => ['type' => 'object', 'properties' => ['n' => self::INT, 'next' => ['$ref' => '#/$defs/Node'], 'list' => ['type' => 'array', 'items' => ['$ref' => '#/$defs/Node']]]],
            'a/b~c' => self::INT,
            'Loop' => ['anyOf' => [['$ref' => '#/$defs/Loop'], self::INT]],
            'Mutual' => ['allOf' => [['$ref' => '#/$defs/Lautum']]],
            'Lautum' => ['allOf' => [['$ref' => '#/$defs/Mutual']], 'properties' => ['a' => self::INT]],
        ]];

        yield 'a recursive definition' => ['f[n]=1&f[next][n]=2&f[next][next][n]=3', ['$ref' => '#/$defs/Node'] + $defs, ['ok', '{"n":1,"next":{"n":2,"next":{"n":3}}}']];
        yield 'a recursive list' => ['f[list][0][list][0][n]=3', ['$ref' => '#/$defs/Node'] + $defs, ['ok', '{"list":[{"list":[{"n":3}]}]}']];
        yield 'an escaped definition name' => ['f=5', ['$ref' => '#/$defs/a~1b~0c'] + $defs, ['ok', '5']];
        yield 'a type beside a reference' => ['f=5', ['type' => 'integer', '$ref' => '#/$defs/a~1b~0c'] + $defs, ['ok', '5']];
        yield 'a definition that names itself' => ['f=5', ['$ref' => '#/$defs/Loop'] + $defs, ['ok', '5']];
        yield 'definitions that name each other' => ['f[a]=5', ['$ref' => '#/$defs/Mutual'] + $defs, ['ok', '{"a":5}']];
        yield 'a definition that is not carried' => ['f=5', ['$ref' => '#/$defs/Missing'] + $defs, ['ok', '"5"']];
    }

    /**
     * What the style leaves undefined is read the way PHP reads it, so PHP
     * is the oracle. Object members are generated with letters only: PHP
     * rewrites a dot and a space of a name, which is its history and not a
     * reading worth agreeing with.
     *
     * @param array<array-key, mixed> $value
     */
    #[Property(runs: 300, generators: [DeepObjectGenerators::class, 'tree'])]
    public function readsNestedValuesTheWayPhpDoes(array $value): void
    {
        $wire = http_build_query(['f' => $value], encoding_type: PHP_QUERY_RFC3986);
        parse_str($wire, $php);
        Classify::cover(condition: array_filter($value, is_array(...)) !== [], label: 'nested', minPercent: 20.0);
        Classify::cover(condition: array_is_list($value), label: 'list', minPercent: 10.0);

        $decoded = (new DeepObjectDecoder())->decode('f', $wire, [], []);

        Assert::same(json_encode($decoded, JSON_THROW_ON_ERROR), json_encode($php['f'], JSON_THROW_ON_ERROR));
    }

    #[DataProvider('claimProvider')]
    public function claimsTheNameAndItsBrackets(string $key, bool $claimed): void
    {
        Assert::same(DeepObjectDecoder::claims('f', $key), $claimed);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function claimProvider(): iterable
    {
        yield 'the name' => ['f', true];
        yield 'a member' => ['f[a]', true];
        yield 'an unclosed bracket' => ['f[', true];
        yield 'a longer name' => ['fo', false];
        yield 'a member of a longer name' => ['fo[a]', false];
        yield 'a name that ends the same' => ['of', false];
        yield 'nothing' => ['', false];
    }
}
