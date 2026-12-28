<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Validation;

/**
 * Reads a body that is a sequence of values — JSON lines, a JSON text
 * sequence, a stream of server-sent events — as the list OAS 3.2 maps it to.
 * The body is a complete message here, never an open stream.
 *
 * @internal
 */
final readonly class SequentialBodyDecoder
{
    private const array BLANK_LINES_ALLOWED = ['application/x-ndjson', 'application/ndjson'];

    /** Whether an actual or declared media type is a sequence this class reads. */
    public static function reads(string $mediaType): bool
    {
        $normalized = MediaType::normalize($mediaType);

        return $normalized === 'application/jsonl'
            || in_array($normalized, self::BLANK_LINES_ALLOWED, strict: true)
            || $normalized === 'text/event-stream'
            || self::isJsonTextSequence($normalized);
    }

    /** @return list<mixed> */
    public function decode(string $body, string $mediaType): array
    {
        $normalized = MediaType::normalize($mediaType);

        return match (true) {
            $normalized === 'text/event-stream' => $this->events($body),
            self::isJsonTextSequence($normalized) => $this->jsonTexts($body),
            default => $this->jsonLines($body, blankLines: in_array($normalized, self::BLANK_LINES_ALLOWED, strict: true)),
        };
    }

    private static function isJsonTextSequence(string $normalized): bool
    {
        return $normalized === 'application/json-seq' || str_ends_with($normalized, '+json-seq');
    }

    /**
     * One JSON text per line; the last line may go without its terminator.
     * NDJSON lets a parser skip empty lines, and servers send them to keep a
     * connection alive; JSON Lines says every line is a value.
     *
     * @return list<mixed>
     */
    private function jsonLines(string $body, bool $blankLines): array
    {
        $lines = explode("\n", $body);
        if (end($lines) === '') {
            array_pop($lines);
        }
        $items = [];
        foreach ($lines as $index => $line) {
            if ($blankLines && trim($line, " \t\r") === '') {
                continue;
            }
            /** @psalm-var mixed */
            $items[] = $this->json($line, 'line', $index + 1);
        }

        return $items;
    }

    /**
     * RFC 7464: every text starts with a record separator and ends with a
     * line feed. A number or a literal has no end of its own, so without
     * whitespace after it the text may have been cut short, and is refused.
     *
     * @return list<mixed>
     */
    private function jsonTexts(string $body): array
    {
        $texts = explode("\x1E", $body);
        if (array_shift($texts) !== '') {
            throw new BodyDecodingFailed('JSON text sequence does not start with a record separator');
        }
        $items = [];
        foreach ($texts as $index => $text) {
            // "Multiple consecutive RS octets do not denote empty sequence elements".
            if ($text === '') {
                continue;
            }
            if (preg_match('/[\s"\]}]\z/', $text) !== 1) {
                throw new BodyDecodingFailed(sprintf('Sequence text %d is truncated', $index + 1));
            }
            /** @psalm-var mixed */
            $items[] = $this->json($text, 'text', $index + 1);
        }

        return $items;
    }

    /** @param 'line'|'text' $unit */
    private function json(string $text, string $unit, int $number): mixed
    {
        try {
            return json_decode($text, depth: 64, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new BodyDecodingFailed(sprintf('Sequence %s %d is not valid JSON', $unit, $number), $exception->getCode(), previous: $exception);
        }
    }

    /**
     * The events of the stream as the HTML standard parses them: comments,
     * unknown fields and an unreadable `retry` or `id` are ignored, `data`
     * lines are joined, a block without `data` dispatches nothing. A field is
     * present in the item when the block sets it.
     *
     * One deviation: a last block without its blank line is judged. A client
     * would drop it, and dropping it here would leave content nobody checked.
     *
     * @return list<object>
     */
    private function events(string $body): array
    {
        if (preg_match('//u', $body) !== 1) {
            throw new BodyDecodingFailed('Event stream is not valid UTF-8');
        }
        if (str_starts_with($body, "\xEF\xBB\xBF")) {
            $body = substr($body, 3);
        }
        $events = [];
        $event = [];
        $data = [];
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $body) . "\n") as $line) {
            if ($line === '') {
                if ($data !== []) {
                    $events[] = (object) ($event + ['data' => implode("\n", $data)]);
                }
                $event = [];
                $data = [];

                continue;
            }
            [$field, $value] = array_pad(explode(':', $line, 2), 2, '');
            if (str_starts_with($value, ' ')) {
                $value = substr($value, 1);
            }
            if ($field === 'data') {
                $data[] = $value;
            } elseif ($field === 'event' || ($field === 'id' && !str_contains($value, "\0"))) {
                $event[$field] = $value;
            } elseif ($field === 'retry' && preg_match('/^[0-9]+\z/', $value) === 1) {
                $event['retry'] = $this->integer($value);
            }
        }

        return $events;
    }

    /** Digits past PHP's range keep their magnitude as a float. */
    private function integer(string $digits): int|float
    {
        $integer = (int) $digits;

        return $integer === PHP_INT_MAX ? (float) $digits : $integer;
    }
}
