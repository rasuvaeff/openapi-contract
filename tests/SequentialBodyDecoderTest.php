<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Tests;

use Rasuvaeff\OpenApiContract\Internal\Validation\BodyDecodingFailed;
use Rasuvaeff\OpenApiContract\Internal\Validation\SequentialBodyDecoder;
use Rasuvaeff\OpenApiContract\Tests\Support\Refusal;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(SequentialBodyDecoder::class)]
final class SequentialBodyDecoderTest
{
    public function namesTheTypesItReads(): void
    {
        foreach (['application/jsonl', 'Application/JSONL; charset=utf-8', 'application/x-ndjson', 'application/ndjson', 'application/json-seq', 'application/geo+json-seq', 'text/event-stream'] as $type) {
            Assert::true(SequentialBodyDecoder::reads($type), $type);
        }
        foreach (['application/json', 'application/geo+json', 'text/plain', 'multipart/mixed', '*/*', 'text/*', ''] as $type) {
            Assert::false(SequentialBodyDecoder::reads($type), $type);
        }
    }

    #[DataProvider('bodyProvider')]
    public function readsTheItems(string $type, string $body, string $expected): void
    {
        Assert::same(json_encode((new SequentialBodyDecoder())->decode($body, $type), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $expected);
    }

    public static function bodyProvider(): iterable
    {
        $lines = 'application/jsonl';
        yield 'lines' => [$lines, "{\"a\":1}\n[]\nnull\n", '[{"a":1},[],null]'];
        yield 'the deepest line read' => [$lines, str_repeat('[', 63) . str_repeat(']', 63), '[' . str_repeat('[', 63) . str_repeat(']', 63) . ']'];
        yield 'no final terminator' => [$lines, "1\n2", '[1,2]'];
        yield 'CRLF' => [$lines, "1\r\n2\r\n", '[1,2]'];
        yield 'no lines' => [$lines, '', '[]'];
        yield 'NDJSON skips blank lines' => ['Application/X-NDJSON; charset=utf-8', "\n1\n \t\r\n2\n\n", '[1,2]'];
        yield 'the unregistered NDJSON name too' => ['application/ndjson', "1\n\n", '[1]'];

        $texts = 'application/json-seq';
        yield 'texts' => [$texts, "\x1E{\"a\":1}\n\x1E\"b\"\n\x1E3\n", '[{"a":1},"b",3]'];
        yield 'repeated separators' => [$texts, "\x1E\x1E1\n", '[1]'];
        yield 'a text over several lines' => ['application/geo+json-seq', "\x1E{\n\"a\": 1\n}\n", '[{"a":1}]'];
        yield 'a self-delimited text without its line feed' => [$texts, "\x1E[1]\x1E{}\x1E\"x\"", '[[1],{},"x"]'];

        $events = 'text/event-stream';
        yield 'the example of the specification' => [
            $events,
            "event: addString\ndata: This data is formatted\ndata: across two lines\nretry: 5\n\nevent: addInt64\ndata: 1234\nunknownField: this is ignored\n\n: This is a comment\nevent: addJSON\ndata: {\"foo\": 42}\n",
            '[{"event":"addString","retry":5,"data":"This data is formatted\nacross two lines"},{"event":"addInt64","data":"1234"},{"event":"addJSON","data":"{\"foo\": 42}"}]',
        ];
        yield 'CR and CRLF end a line' => [$events, "data: a\r\rdata: b\r\n\r\n", '[{"data":"a"},{"data":"b"}]'];
        yield 'a byte order mark' => [$events, "\xEF\xBB\xBFdata: a\n\n", '[{"data":"a"}]'];
        yield 'one space is dropped, no more' => [$events, "data:  a\ndata:b\n\n", '[{"data":" a\nb"}]'];
        yield 'a colon in the value' => [$events, "data: a: b\n\n", '[{"data":"a: b"}]'];
        yield 'a field without a colon' => [$events, "data\n\n", '[{"data":""}]'];
        yield 'two empty data lines' => [$events, "data\ndata\n\n", '[{"data":"\n"}]'];
        yield 'a block without data' => [$events, "event: ping\nid: 1\n\ndata: a\n\n", '[{"data":"a"}]'];
        yield 'the last field wins' => [$events, "event: a\nevent: b\nid: 1\nid:\ndata: x\n\n", '[{"event":"b","id":"","data":"x"}]'];
        yield 'an id with a null' => [$events, "id: a\0b\ndata: x\n\n", '[{"data":"x"}]'];
        yield 'a retry that is no number' => [$events, "retry: 5s\nretry: -1\nretry:\ndata: x\n\n", '[{"data":"x"}]'];
        yield 'a retry with leading zeros' => [$events, "retry: 007\ndata: x\n\n", '[{"retry":7,"data":"x"}]'];
        yield 'a retry past the integer range' => [$events, "retry: 100000000000000000000\ndata: x\n\n", '[{"retry":1.0e+20,"data":"x"}]'];
        yield 'field names are case-sensitive' => [$events, "Data: x\n\n", '[]'];
        yield 'comments alone' => [$events, ": keep-alive\n\n: keep-alive\n\n", '[]'];
        yield 'an unfinished last block is an item' => [$events, "data: a\n\ndata: b", '[{"data":"a"},{"data":"b"}]'];
        yield 'an empty stream' => [$events, '', '[]'];
    }

    #[DataProvider('refusalProvider')]
    public function refusesABodyThatIsNoSequence(string $type, string $body, string $message): void
    {
        Assert::same(Refusal::of(static fn() => (new SequentialBodyDecoder())->decode($body, $type)), [BodyDecodingFailed::class, $message]);
    }

    public static function refusalProvider(): iterable
    {
        $deep = str_repeat('[', 64) . str_repeat(']', 64);
        yield 'a broken line' => ['application/jsonl', "1\n{\n", 'Sequence line 2 is not valid JSON'];
        yield 'a blank line in JSON Lines' => ['application/jsonl', "1\n\n2\n", 'Sequence line 2 is not valid JSON'];
        yield 'the number of a line counts blank ones' => ['application/x-ndjson', "\n\nx\n", 'Sequence line 3 is not valid JSON'];
        yield 'a line too deep' => ['application/jsonl', $deep, 'Sequence line 1 is not valid JSON'];
        yield 'no record separator' => ['application/json-seq', "1\n\x1E2\n", 'JSON text sequence does not start with a record separator'];
        yield 'a truncated number' => ['application/json-seq', "\x1E1\n\x1E12", 'Sequence text 2 is truncated'];
        yield 'a truncated literal before the next text' => ['application/json-seq', "\x1Etrue\x1E1\n", 'Sequence text 1 is truncated'];
        yield 'a broken text' => ['application/json-seq', "\x1E1\n\x1E{]", 'Sequence text 2 is not valid JSON'];
        yield 'an event stream of another charset' => ['text/event-stream', "data: \xFF\n\n", 'Event stream is not valid UTF-8'];
    }

    /** @param list<mixed> $items */
    #[Property(runs: 200)]
    public function everyJsonFramingReadsBackWhatWasWritten(array $items): void
    {
        $texts = array_map(static fn(mixed $item): string => json_encode($item, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $items);
        $decoder = new SequentialBodyDecoder();
        $expected = array_map(static fn(string $text): mixed => json_decode($text, flags: JSON_THROW_ON_ERROR), $texts);

        Assert::equals($decoder->decode(implode("\n", $texts), 'application/jsonl'), $expected);
        Assert::equals($decoder->decode(implode('', array_map(static fn(string $text): string => $text . "\n\n", $texts)), 'application/x-ndjson'), $expected);
        Assert::equals($decoder->decode(implode('', array_map(static fn(string $text): string => "\x1E" . $text . "\n", $texts)), 'application/json-seq'), $expected);
    }

    /** @return array<string, ArbitraryInterface<mixed>> */
    public static function everyJsonFramingReadsBackWhatWasWrittenGenerators(): array
    {
        return ['items' => Gen::arrayOf(Gen::json())];
    }

    /** @param list<string> $lines */
    #[Property(runs: 200)]
    public function anEventReadsBackItsDataWhateverEndsTheLines(array $lines, string $terminator): void
    {
        $body = implode('', array_map(static fn(string $line): string => 'data: ' . $line . $terminator, $lines)) . $terminator;

        Assert::equals((new SequentialBodyDecoder())->decode($body . $body, 'text/event-stream'), array_fill(0, 2, (object) ['data' => implode("\n", $lines)]));
    }

    /** @return array<string, ArbitraryInterface<mixed>> */
    public static function anEventReadsBackItsDataWhateverEndsTheLinesGenerators(): array
    {
        return [
            'lines' => Gen::nonEmptyArrayOf(Gen::stringFrom("a: {\"я\0")),
            'terminator' => Gen::elements(["\n", "\r", "\r\n"]),
        ];
    }
}
