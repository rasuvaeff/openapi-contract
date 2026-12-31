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
use Rasuvaeff\OpenApiContract\Internal\Compilation\SchemaShape;
use Rasuvaeff\OpenApiContract\Internal\Compilation\SecurityRequirementCompiler;
use Rasuvaeff\OpenApiContract\Internal\Compilation\SequentialMedia;
use Rasuvaeff\OpenApiContract\Internal\Compilation\ServerCompiler;
use Rasuvaeff\OpenApiContract\Internal\Exception\UnsupportedSchema;
use Rasuvaeff\OpenApiContract\Internal\Validation\MessageReading;
use Rasuvaeff\OpenApiContract\Internal\Validation\MultipartBodyDecoder;
use Rasuvaeff\OpenApiContract\Internal\Validation\RequestValidator;
use Rasuvaeff\OpenApiContract\Internal\Validation\ResponseValidator;
use Rasuvaeff\OpenApiContract\Tests\Support\Refusal;
use Rasuvaeff\OpenApiContract\ValidationResult;
use Rasuvaeff\OpenApiContract\Violation;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

/** Content OAS 3.2 reads item by item, and `Set-Cookie` line by line. */
#[Test]
#[Covers(DocumentCompiler::class)]
#[Covers(DeclaredShape::class)]
#[Covers(MessageCompiler::class)]
#[Covers(OperationCompiler::class)]
#[Covers(ParameterCompiler::class)]
#[Covers(SchemaShape::class)]
#[Covers(SecurityRequirementCompiler::class)]
#[Covers(ServerCompiler::class)]
#[Covers(OperationSchemas::class)]
#[Covers(SequentialMedia::class)]
#[Covers(MessageReading::class)]
#[Covers(MultipartBodyDecoder::class)]
#[Covers(RequestValidator::class)]
#[Covers(ResponseValidator::class)]
final class OpenApi32StreamsTest
{
    private const array ITEM = ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'integer']]];

    private const string LINES = 'application/jsonl';

    /** @param list<string> $expected code, instance path and the tail of the pointer */
    #[DataProvider('sequenceProvider')]
    public function judgesASequenceInBothDirections(string $type, array $media, string $body, array $expected, string $version = '3.2.0', ?string $declared = null): void
    {
        $contract = $this->contract($declared ?? $type, $media, $version);

        Assert::same($this->summary($contract->validateRequest($this->request($type, $body))), array_map(static fn(string $line): string => 'request.' . $line, $expected));
        Assert::same($this->summary($contract->validateResponse('POST /x', $this->response($type, $body))), array_map(static fn(string $line): string => 'response.' . $line, $expected));
    }

    public static function sequenceProvider(): iterable
    {
        $list = ['type' => 'array', 'items' => self::ITEM, 'maxItems' => 2];
        $event = ['type' => 'object', 'required' => ['data', 'event'], 'properties' => ['event' => ['enum' => ['add']], 'retry' => ['type' => 'integer', 'maximum' => 10]]];

        yield 'every item is judged' => [self::LINES, ['itemSchema' => self::ITEM], "{\"a\":1}\n{\"a\":\"x\"}\n{}\n", ['body.schema $[1].a itemSchema', 'body.schema $[2].a itemSchema']];
        yield 'valid items' => [self::LINES, ['itemSchema' => self::ITEM], "{\"a\":1}\n{\"a\":2}", []];
        yield 'schema judges the whole list' => [self::LINES, ['schema' => $list], "{\"a\":1}\n{\"a\":2}\n{\"a\":3}\n", ['body.schema $ schema']];
        yield 'schema judges the items too' => [self::LINES, ['schema' => $list], '{"a":"x"}', ['body.schema $[0].a schema']];
        yield 'both apply' => [self::LINES, ['schema' => ['minItems' => 2], 'itemSchema' => self::ITEM], '{}', ['body.schema $ schema', 'body.schema $[0].a itemSchema']];
        yield 'an itemSchema of false' => [self::LINES, ['itemSchema' => false], "1\n", ['body.schema $ itemSchema']];
        yield 'an itemSchema of true still reads the items' => [self::LINES, ['itemSchema' => true], "1\n{", ['body.decode $ *']];
        yield 'an empty itemSchema' => [self::LINES, ['itemSchema' => []], "1\n\"x\"\n", []];
        yield 'a schema of false beside itemSchema' => [self::LINES, ['schema' => false, 'itemSchema' => []], "1\n", ['body.schema $ *']];
        yield 'an object schema describes no list' => [self::LINES, ['schema' => self::ITEM], '{"a":1}', ['body.schema $ schema']];
        yield 'a string schema keeps describing the text' => [self::LINES, ['schema' => ['type' => 'string', 'pattern' => '^1']], "1\n{", []];
        yield 'no schema at all' => [self::LINES, [], "1\n{", []];
        yield 'an encoding makes no list of JSON lines' => [self::LINES, ['itemEncoding' => []], '{', []];
        yield 'events' => ['text/event-stream', ['itemSchema' => $event], "event: add\nretry: 5\ndata: 1\n\nevent: drop\nretry: 50\ndata: 1\n\n", ['body.schema $[1].event itemSchema', 'body.schema $[1].retry itemSchema']];
        yield 'an unfinished last event' => ['text/event-stream', ['itemSchema' => $event], "event: drop\ndata: 1", ['body.schema $[0].event itemSchema']];
        yield 'a JSON text sequence' => ['application/geo+json-seq', ['itemSchema' => self::ITEM], "\x1E{\"a\":\"x\"}\n", ['body.schema $[0].a itemSchema']];
        yield 'a declared range' => ['application/x-ndjson', ['schema' => $list], '{"a":"x"}', ['body.schema $[0].a schema'], '3.2.0', 'application/*'];
        yield 'under 3.1 nothing is read item by item' => [self::LINES, ['schema' => $list, 'itemSchema' => false], '{', ['body.unsupported $ ' . '*'], '3.1.0'];
    }

    public function resolvesTheReferencesOfPositionalEncodings(): void
    {
        $components = ['components' => ['headers' => ['N' => ['required' => true, 'schema' => ['$ref' => '#/components/schemas/N']]], 'schemas' => ['N' => ['type' => 'integer']]]];
        $encoding = ['headers' => ['X-N' => ['$ref' => '#/components/headers/N']]];
        foreach ([['prefixEncoding' => [$encoding]], ['itemEncoding' => $encoding]] as $fields) {
            $contract = $this->contract('multipart/mixed', ['itemSchema' => ['$ref' => '#/components/schemas/N']] + $fields, extra: $components);
            $verdict = fn(string $headers, string $content): array => array_map(static fn(Violation $violation): string => $violation->message, $contract->validateRequest($this->request('multipart/mixed; boundary=b', self::parts([$headers, $content])))->violations);

            Assert::same($verdict('', '1'), ['Multipart property "[0]" requires header "X-N"']);
            Assert::same($verdict("X-N: z\r\n", '1'), ['Multipart property "[0]" header "X-N" does not match its schema']);
            Assert::same($verdict("X-N: 1\r\n", 'z'), ['Request body member "$[0]" does not satisfy "type"']);
            Assert::same($verdict("X-N: 1\r\n", '1'), []);
        }
    }

    public function pointsAtTheDeclarationInFull(): void
    {
        $contract = $this->contract(self::LINES, ['itemSchema' => self::ITEM]);

        Assert::same($contract->validateRequest($this->request(self::LINES, '{}'))->violations[0]->specPointer, '/paths/~1x/post/requestBody/content/application~1jsonl/itemSchema');
        Assert::same($contract->validateResponse('POST /x', $this->response(self::LINES, '{}'))->violations[0]->specPointer, '/paths/~1x/post/responses/200/content/application~1jsonl/itemSchema');
        Assert::same($contract->validateResponse('POST /x', $this->response(self::LINES, '{'))->violations[0]->specPointer, '/paths/~1x/post/responses/200/content/application~1jsonl');
    }

    public function positionalFieldsAreReadOnlyWhereTheyApply(): void
    {
        foreach ([['multipart/mixed', '3.1.0'], ['application/json', '3.2.0'], [self::LINES, '3.2.0']] as [$type, $version]) {
            $contract = $this->contract($type, ['prefixEncoding' => 'x', 'itemEncoding' => 'x'], $version);

            Assert::same(count($contract->operations()), 1);
        }
    }

    #[DataProvider('brokenEncodingProvider')]
    public function compilesTheHeadersOfEveryEncoding(array $media): void
    {
        [$class, $message] = Refusal::of(fn() => $this->contract('multipart/mixed', $media));

        Assert::same([$class, $message], [UnsupportedSchema::class, 'Unsupported schema keyword "contentSchema": assertion is outside the v0.1 support matrix']);
    }

    public static function brokenEncodingProvider(): iterable
    {
        $fine = ['headers' => ['X-A' => ['schema' => ['type' => 'string']]]];
        $broken = ['headers' => ['X-A' => ['schema' => ['type' => 'string', 'contentSchema' => []]]]];

        yield 'the second by name' => [['encoding' => ['a' => $fine, 'b' => $broken]]];
        yield 'the only one by name' => [['schema' => self::ITEM, 'encoding' => ['b' => $broken]]];
        yield 'the second by position' => [['prefixEncoding' => [$fine, $broken]]];
        yield 'the item' => [['prefixEncoding' => [$fine, $fine], 'itemEncoding' => $broken]];
    }

    public function keepsTheViolationsOfTheHeaders(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.2.0', 'paths' => ['/x' => ['get' => ['responses' => ['200' => [
            'headers' => ['X-Id' => ['required' => true, 'schema' => ['type' => 'string']]],
            'content' => [self::LINES => ['itemSchema' => self::ITEM]],
        ]]]]]]);

        Assert::same(
            array_map(static fn(Violation $violation): string => $violation->code, $contract->validateResponse('GET /x', $this->response(self::LINES, '{}'))->violations),
            ['response.header.missing', 'response.body.schema'],
        );
    }

    public function carriesTheDefinitionsOfARecursiveItem(): void
    {
        $node = ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer'], 'next' => ['$ref' => '#/components/schemas/Node']]];
        $contract = $this->contract(self::LINES, ['itemSchema' => ['$ref' => '#/components/schemas/Node']], extra: ['components' => ['schemas' => ['Node' => $node]]]);

        Assert::same($this->summary($contract->validateRequest($this->request(self::LINES, '{"id":1,"next":{"id":2,"next":{"id":"x"}}}'))), ['request.body.schema $[0].next.next.id itemSchema']);
        Assert::true($contract->validateRequest($this->request(self::LINES, '{"id":1,"next":{"id":2}}'))->isValid());
    }

    public function namesTheDialectInsideAnItemSchema(): void
    {
        $contract = $this->contract(self::LINES, ['itemSchema' => ['$schema' => 'https://json-schema.org/draft/2020-12/schema'] + self::ITEM]);

        Assert::same($this->summary($contract->validateRequest($this->request(self::LINES, '{"a":"x"}'))), ['request.body.schema $[0].a itemSchema']);
    }

    public function anItemIsReadInTheDirectionOfItsBody(): void
    {
        $contract = $this->contract(self::LINES, ['itemSchema' => ['type' => 'object', 'required' => ['id', 'secret'], 'properties' => ['id' => ['readOnly' => true], 'secret' => ['writeOnly' => true]]]]);

        Assert::true($contract->validateRequest($this->request(self::LINES, '{"secret":1}'))->isValid());
        Assert::true($contract->validateResponse('POST /x', $this->response(self::LINES, '{"id":1}'))->isValid());
        Assert::same($this->summary($contract->validateRequest($this->request(self::LINES, '{"id":1}'))), ['request.body.schema $[0].secret itemSchema']);
    }

    /** @param list<string> $expected */
    #[DataProvider('emptyProvider')]
    public function anEmptyResponseIsAListOfNoItems(array $media, array $expected, string $type = self::LINES, int $status = 200, string $version = '3.2.0'): void
    {
        $contract = $this->contract($type, $media, $version);

        Assert::same($this->summary($contract->validateResponse('POST /x', $this->response($type, '', $status))), $expected);
    }

    public static function emptyProvider(): iterable
    {
        $list = ['schema' => ['type' => 'array', 'minItems' => 1]];

        yield 'itemSchema' => [['itemSchema' => self::ITEM], []];
        yield 'events' => [['itemSchema' => self::ITEM], [], 'text/event-stream'];
        yield 'an array that may be empty' => [['schema' => ['type' => 'array']], []];
        yield 'an array that may not' => [$list, ['response.body.schema $ schema']];
        yield 'a status without a body' => [$list, [], self::LINES, 204];
        yield 'a string schema' => [['schema' => ['type' => 'string']], ['response.body.missing $ content']];
        yield 'multipart has at least one part' => [$list, ['response.body.missing $ content'], 'multipart/mixed'];
        yield 'under 3.1' => [$list, ['response.body.missing $ content'], self::LINES, 200, '3.1.0'];
    }

    public function anEmptyResponseToHeadIsNotJudged(): void
    {
        $contract = Contract::fromArray(['openapi' => '3.2.0', 'paths' => ['/x' => ['head' => ['responses' => ['200' => ['content' => [self::LINES => ['schema' => ['type' => 'array', 'minItems' => 1]]]]]]]]]);

        Assert::true($contract->validateResponse('HEAD /x', $this->response(self::LINES, ''))->isValid());
    }

    public function aRequiredRequestBodyStillHasToBeSent(): void
    {
        $contract = $this->contract(self::LINES, ['itemSchema' => self::ITEM], required: true);

        Assert::same($this->summary($contract->validateRequest($this->request(self::LINES, ''))), ['request.body.missing $ requestBody']);
    }

    /** @param list<string> $expected messages of the decoding failure, or the summary of the others */
    #[DataProvider('partsProvider')]
    public function judgesPartsByPosition(array $media, string $body, array $expected, string $type = 'multipart/mixed'): void
    {
        $contract = $this->contract($type, $media);
        foreach (['request' => $contract->validateRequest($this->request($type . '; boundary=b', $body)), 'response' => $contract->validateResponse('POST /x', $this->response($type . '; boundary=b', $body))] as $side => $result) {
            $actual = array_map(static fn(Violation $violation): string => str_ends_with($violation->code, '.decode') ? $violation->message : substr($violation->code, strlen($side) + 1) . ' ' . $violation->instancePath, $result->violations);

            Assert::same($actual, array_map(static fn(string $line): string => sprintf($line, $side), $expected));
        }
    }

    public static function partsProvider(): iterable
    {
        $json = "Content-Type: application/json\r\n";
        $two = ['schema' => ['type' => 'array', 'prefixItems' => [self::ITEM], 'items' => ['type' => 'integer', 'minimum' => 5]]];
        $image = ['itemSchema' => [], 'itemEncoding' => ['contentType' => 'image/png, image/jpeg', 'headers' => ['X-N' => ['required' => true, 'schema' => ['type' => 'integer']], 'X-No' => ['schema' => false]]]];

        yield 'valid parts' => [$two, self::parts([$json, '{"a":1}'], ['', '7'], ["Content-Type: text/plain\r\n", '8']), []];
        yield 'each by the schema at its position' => [$two, self::parts([$json, '{"a":"x"}'], ['', '7'], ['', '3']), ['body.schema $[0].a', 'body.schema $[2]']];
        yield 'the type may be left out' => [['schema' => ['items' => ['type' => 'integer']]], self::parts(['', 'x']), ['body.schema $[0]']];
        yield 'prefixItems, then items, then itemSchema' => [
            ['schema' => ['prefixItems' => [['type' => 'integer']], 'items' => ['type' => 'boolean']], 'itemSchema' => []],
            self::parts(['', '1'], ['', 'true']), [],
        ];
        yield 'both encodings without a schema' => [['prefixEncoding' => [[]], 'itemEncoding' => ['contentType' => 'text/css']], self::parts(['', 'x'], ['', 'x']), ['Multipart property "[1]" has content type "text/plain", expected "text/css"']];
        yield 'or prefixItems name it' => [['schema' => ['prefixItems' => [['type' => 'integer']]]], self::parts(['', 'x']), ['body.schema $[0]']];
        yield 'itemSchema' => [['itemSchema' => self::ITEM], self::parts([$json, '{"a":1}'], [$json, '{}']), ['body.schema $[1].a']];
        yield 'a JSON string stays a string' => [['itemSchema' => ['type' => 'integer']], self::parts([$json, '"7"']), ['body.schema $[0]']];
        yield 'a part that is broken JSON' => [['itemSchema' => []], self::parts([$json, '{']), ['Multipart property "[0]" is not valid JSON']];
        yield 'a part of any type without an encoding' => [['itemSchema' => ['type' => 'string']], self::parts(["Content-Type: application/xml\r\n", '<a/>']), []];
        yield 'binary content' => [$image, self::parts(["content-type: image/png\r\nX-N: 1\r\n", "\x89PNG\xFF\0"]), []];
        yield 'the encoding of the item names its type' => [$image, self::parts(["Content-Type: image/gif\r\nX-N: 1\r\n", 'x']), ['Multipart property "[0]" has content type "image/gif", expected "image/png, image/jpeg"']];
        yield 'a missing part header' => [$image, self::parts(["Content-Type: image/png\r\nX-N: 1\r\n", 'x'], ["Content-Type: image/png\r\n", 'x']), ['Multipart property "[1]" requires header "X-N"']];
        yield 'a part header that does not match' => [$image, self::parts(["Content-Type: image/png\r\nX-N: x\r\n", 'x']), ['Multipart property "[0]" header "X-N" does not match its schema']];
        yield 'a part header that must be absent' => [$image, self::parts(["Content-Type: image/png\r\nX-N: 1\r\nX-No: 1\r\n", 'x']), ['Multipart property "[0]" must not have header "X-No"']];
        $prefixed = ['itemSchema' => [], 'prefixEncoding' => [['contentType' => 'text/html'], []], 'itemEncoding' => ['contentType' => 'text/css']];
        yield 'prefixEncoding comes first, an empty one allows anything' => [$prefixed, self::parts(["Content-Type: text/html\r\n", 'x'], ["Content-Type: a/b\r\n", 'x'], ["Content-Type: text/css\r\n", 'x']), []];
        yield 'then itemEncoding' => [$prefixed, self::parts(["Content-Type: text/html\r\n", 'x'], ['', 'x'], ["Content-Type: text/html\r\n", 'x']), ['Multipart property "[2]" has content type "text/html", expected "text/css"']];
        yield 'an encoding without a schema' => [['itemEncoding' => ['contentType' => 'text/css']], self::parts(['', 'x']), ['Multipart property "[0]" has content type "text/plain", expected "text/css"']];
        yield 'a prefixEncoding without a schema' => [['prefixEncoding' => [['contentType' => 'text/css']]], self::parts(['', 'x']), ['Multipart property "[0]" has content type "text/plain", expected "text/css"']];
        yield 'an encoding style means nothing here' => [['itemSchema' => [], 'itemEncoding' => ['style' => 'deepObject', 'explode' => 'x']], self::parts(['', 'x']), []];
        yield 'a preamble and an epilogue' => [['itemSchema' => ['type' => 'integer']], "a comment\r\nof two lines\r\n" . self::parts(['', '1']) . "\r\nthe end", []];
        yield 'a preamble that looks like the boundary' => [['itemSchema' => ['type' => 'integer']], "--bc\r\n" . self::parts(['', '1']), []];
        yield 'a part without headers keeps its blank lines' => [['itemSchema' => ['const' => "a\r\n\r\nb"]], self::parts(['', "a\r\n\r\nb"]), []];
        yield 'another multipart type' => [['itemSchema' => ['type' => 'integer']], self::parts(['', 'x']), ['body.schema $[0]'], 'multipart/related'];
        yield 'no parts' => [['itemSchema' => []], '--b--', ['Multipart %s body has invalid boundary framing']];
        yield 'no closing boundary' => [['itemSchema' => []], "--b\r\n\r\nx", ['Multipart %s body has an invalid closing boundary']];
    }

    public function partsByNameAreReadAsBefore(): void
    {
        $body = self::parts(["Content-Disposition: form-data; name=\"a\"\r\n", 'x']);
        $contract = $this->contract('multipart/mixed', ['schema' => self::ITEM]);

        Assert::same($this->summary($contract->validateRequest($this->request('multipart/mixed; boundary=b', $body))), ['request.body.schema $.a schema']);
        Assert::same($contract->validateResponse('POST /x', $this->response('multipart/mixed; boundary=b', $body))->violations[0]->code, 'response.body.unsupported');
        foreach ([['schema' => ['type' => 'array']], ['schema' => ['required' => ['a']]]] as $index => $media) {
            $type = $index === 0 ? 'multipart/form-data' : 'multipart/mixed';

            Assert::same(
                $this->contract($type, $media)->validateRequest($this->request($type . '; boundary=b', $body))->violations[0]->message,
                'Multipart request bodies require an object schema',
            );
        }
    }

    /** @param list<string> $expected */
    #[DataProvider('cookieProvider')]
    public function readsSetCookieLineByLine(array $header, array $lines, array $expected, string $version = '3.2.0', string $name = 'Set-Cookie'): void
    {
        $contract = Contract::fromArray(['openapi' => $version, 'paths' => ['/x' => ['get' => ['responses' => ['200' => ['headers' => [$name => $header]]]]]]]);
        $result = $contract->validateResponse('GET /x', new Response(200, [$name => $lines]));

        Assert::same(array_map(static fn(Violation $violation): string => $violation->code, $result->violations), $expected);
    }

    public static function cookieProvider(): iterable
    {
        $expires = 'Expires=Wed, 09 Jun 2021 10:18:14 GMT';
        $lines = ['lang=en-US; ' . $expires, 'foo=bar; ' . $expires, 'urlSafeData=Hello%2C%20world%21'];
        $object = static fn(array $schema): array => ['explode' => true, 'schema' => ['type' => 'object'] + $schema];
        // The example of the specification.
        $specified = $object(['required' => ['lang', 'foo', 'urlSafeData'], 'properties' => ['urlSafeData' => ['type' => 'string', 'pattern' => '^[-_.%a-zA-Z0-9]+(;|$)']], 'additionalProperties' => ['pattern' => '; *Expires=']]);

        yield 'cookies by name' => [$specified, $lines, []];
        yield 'a cookie without the required attribute' => [$specified, ['lang=en-US', ...array_slice($lines, 1)], ['response.header.schema']];
        yield 'a cookie that is missing' => [$specified, array_slice($lines, 1), ['response.header.schema']];
        yield 'a value with an equals sign' => [$object(['properties' => ['a' => ['const' => 'b=c; Path=/']]]), ['a=b=c; Path=/'], []];
        yield 'a line without a name' => [$object([]), ['lang'], ['response.header.serialization']];
        yield 'a name twice' => [$object([]), ['a=1; Path=/', 'a=2; Path=/b'], ['response.header.serialization']];
        yield 'an object that is not exploded' => [['explode' => false, 'schema' => ['type' => 'object']], ['a=1'], ['response.header.serialization']];
        $list = ['schema' => ['type' => 'array', 'maxItems' => 2, 'items' => ['pattern' => '^\w+=.*Expires=\w+, \d']]];
        yield 'lines as a list' => [$list, array_slice($lines, 0, 2), []];
        yield 'a list too long' => [$list, [...$lines, $lines[0]], ['response.header.schema']];
        yield 'the name in any case' => [$list, array_slice($lines, 0, 2), [], '3.2.0', 'set-cookie'];
        yield 'a string is the joined value' => [['schema' => ['const' => 'a=1, b=2']], ['a=1', 'b=2'], []];
        yield 'another header is still joined' => [['schema' => ['type' => 'array', 'minItems' => 4]], ['a, b', 'c, d'], [], '3.2.0', 'X-List'];
        yield 'under 3.1 commas split' => [['schema' => ['type' => 'array', 'minItems' => 4]], array_slice($lines, 0, 2), [], '3.1.0'];
    }

    /**
     * @param array<string, mixed> $media
     * @param array<string, mixed> $extra
     */
    private function contract(string $type, array $media, string $version = '3.2.0', array $extra = [], bool $required = false): Contract
    {
        $content = ['content' => [$type => $media]];

        return Contract::fromArray(['openapi' => $version, 'paths' => ['/x' => ['post' => ['requestBody' => $content + ['required' => $required], 'responses' => ['200' => $content, '204' => $content]]]]] + $extra);
    }

    private function request(string $type, string $body): ServerRequest
    {
        return new ServerRequest('POST', '/x', ['Content-Type' => $type], $body);
    }

    private function response(string $type, string $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => $type], $body);
    }

    /** @param array{string, string} ...$parts header lines and content */
    private static function parts(array ...$parts): string
    {
        return implode('', array_map(static fn(array $part): string => "--b\r\n" . $part[0] . "\r\n" . $part[1] . "\r\n", $parts)) . '--b--';
    }

    /** @return list<string> */
    private function summary(ValidationResult $result): array
    {
        return array_map(static function (Violation $violation): string {
            $tail = substr((string) strrchr($violation->specPointer, '/'), 1);

            return sprintf('%s %s %s', $violation->code, $violation->instancePath, $violation->expected === false || preg_match('/(unsupported|decode)$/', $violation->code) === 1 || ($violation->code === 'request.body.schema' && $tail === 'requestBody') ? '*' : str_replace('application~1', '', $tail));
        }, $result->violations);
    }
}
