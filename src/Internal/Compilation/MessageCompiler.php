<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Compilation;

use Rasuvaeff\OpenApiContract\InvalidContract;
use Rasuvaeff\OpenApiContract\Operation;
use Rasuvaeff\OpenApiContract\SchemaDialect;

/**
 * Checks the Request Body Object and the Responses Object of an operation,
 * down to the schemas the validators read out of them.
 *
 * @psalm-import-type CompiledRequestBody from Operation
 * @psalm-import-type CompiledResponses from Operation
 *
 * @internal
 */
final readonly class MessageCompiler
{
    public function __construct(
        private SchemaShape $schemas,
    ) {}

    /**
     * The Request Body Object an operation declares, resolved and checked.
     *
     * A declaration this compiler cannot read is rejected here rather than
     * folded into "no body declared": the response side has always been
     * fail-closed about the same shapes, and a document cannot mean one thing
     * in one direction and nothing in the other.
     *
     * @return CompiledRequestBody
     */
    public function requestBody(mixed $value, string $where, SchemaDialect $dialect): array
    {
        if ($value === null) {
            return [];
        }
        $body = DeclaredShape::object($value, sprintf('requestBody of %s', $where));
        DeclaredShape::assertBoolean($body['required'] ?? null, sprintf('requestBody of %s', $where), 'required');
        $this->assertContent($body['content'] ?? null, sprintf('requestBody of %s', $where), $dialect);

        // The two assertions above are what the shape promises.
        /** @var CompiledRequestBody $body */
        return $body;
    }

    /**
     * `responses` is REQUIRED in 3.0 and optional since 3.1. Left out, it
     * declares no response, so every status is an undeclared one.
     *
     * @param array<array-key, mixed> $operation
     * @return CompiledResponses
     */
    public function responses(array $operation, string $where, SchemaDialect $dialect): array
    {
        if ($dialect !== SchemaDialect::OpenApi30 && !array_key_exists('responses', $operation)) {
            return [];
        }
        $value = $operation['responses'] ?? null;
        if (!is_array($value) || $value === []) {
            throw new InvalidContract('Operation responses must be an object');
        }
        $result = [];
        /** @var mixed $response */
        foreach ($value as $key => $response) {
            if (is_string($key) && str_starts_with($key, 'x-')) {
                continue;
            }
            if (!is_array($response)) {
                throw new InvalidContract(sprintf('Response "%s" must be an object', (string) $key));
            }
            $resolved = $response;
            $position = sprintf('response "%s" of %s', (string) $key, $where);
            $this->assertContent($resolved['content'] ?? null, $position, $dialect);
            $this->assertHeaders($resolved['headers'] ?? null, $position);
            $result[$key] = $resolved;
        }
        if ($result === []) {
            throw new InvalidContract(sprintf('Responses of %s must declare at least one response', $where));
        }

        // The two assertions in the loop are what the shape promises.
        /** @var CompiledResponses $result */
        return $result;
    }

    /**
     * Every Media Type Object a `content` map declares, down to the schemas
     * the validators read out of it: a shape checked here cannot surprise a
     * validator halfway through a request.
     */
    public function assertContent(mixed $content, string $where, SchemaDialect $dialect): void
    {
        if ($content === null) {
            return;
        }
        /** @var mixed $definition */
        foreach (DeclaredShape::object($content, sprintf('content of %s', $where)) as $mediaType => $definition) {
            if (!is_string($mediaType)) {
                throw new InvalidContract(sprintf('OpenAPI content keys of %s must be media type strings', $where));
            }
            $position = sprintf('media type "%s" of %s', $mediaType, $where);
            $media = DeclaredShape::object($definition, $position);
            if ($dialect === SchemaDialect::OpenApi32) {
                SequentialMedia::assertSupported($media, $mediaType, $position);
                $this->schemas->assertSchema($media['itemSchema'] ?? null, 'itemSchema of ' . $position);
                /** @var mixed $declaration */
                foreach (SequentialMedia::isPositional($mediaType) ? SequentialMedia::positionalEncodings($media, $position) : [] as $field => $declaration) {
                    $this->assertEncodingObject($declaration, sprintf('%s of %s', $field, $position));
                }
            }
            $this->schemas->assertSchema($media['schema'] ?? null, $position);
            $this->assertEncoding($media['encoding'] ?? null, $position);
        }
    }

    /** Encoding Objects, and the Header Objects they declare for a multipart part. */
    private function assertEncoding(mixed $encoding, string $where): void
    {
        if ($encoding === null) {
            return;
        }
        /** @var mixed $declaration */
        foreach (DeclaredShape::object($encoding, sprintf('encoding of %s', $where)) as $property => $declaration) {
            if (!is_string($property)) {
                throw new InvalidContract(sprintf('OpenAPI encoding keys of %s must be property name strings', $where));
            }
            $this->assertEncodingObject($declaration, sprintf('encoding "%s" of %s', $property, $where));
        }
    }

    private function assertEncodingObject(mixed $declaration, string $where): void
    {
        $this->assertHeaders(DeclaredShape::object($declaration, $where)['headers'] ?? null, $where);
    }

    private function assertHeaders(mixed $headers, string $where): void
    {
        if ($headers === null) {
            return;
        }
        /** @var mixed $header */
        foreach (DeclaredShape::object($headers, sprintf('headers of %s', $where)) as $name => $header) {
            if (!is_string($name)) {
                throw new InvalidContract(sprintf('OpenAPI header names of %s must be strings', $where));
            }
            $position = sprintf('header "%s" of %s', $name, $where);
            $declaration = DeclaredShape::object($header, $position);
            DeclaredShape::assertBoolean($declaration['required'] ?? null, $position, 'required');
            $this->schemas->assertSchema($declaration['schema'] ?? null, $position);
        }
    }
}
