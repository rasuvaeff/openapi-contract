<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Compilation;

use Rasuvaeff\OpenApiContract\InvalidContract;

/**
 * Compiles the `servers` of a document, a Path Item or an operation.
 *
 * @psalm-type CompiledServer = array{scheme: null|non-empty-string, host: null|non-empty-string, port: null|int, base: non-empty-string}
 *
 * @internal
 */
final readonly class ServerCompiler
{
    /**
     * @param list<CompiledServer>|null $fallback the servers to answer when none are declared; the any-host server when null
     * @return list<CompiledServer>
     */
    public function compile(mixed $servers, ?array $fallback = null): array
    {
        if (!is_array($servers) || $servers === []) {
            return $fallback ?? [['scheme' => null, 'host' => null, 'port' => null, 'base' => '/']];
        }
        $compiled = [];
        /** @var mixed $server */
        foreach ($servers as $server) {
            if (!is_array($server)) {
                throw new InvalidContract('OpenAPI server must contain a URL');
            }
            $url = $server['url'] ?? null;
            if (!is_string($url) || $url === '') {
                throw new InvalidContract('OpenAPI server must contain a URL');
            }
            $compiled[] = $this->compileServerUrl($this->substituteServerVariables($url, $server['variables'] ?? null), $url);
        }

        return $compiled;
    }

    private function substituteServerVariables(string $url, mixed $variables): string
    {
        if (preg_match_all('/\{([^{}]+)\}/', $url, $matches) === false) {
            throw new \LogicException('Server URL template parsing failed');
        }
        /** @var list<string> $placeholders */
        $placeholders = $matches[1];
        if ($placeholders === []) {
            return $url;
        }
        if (!is_array($variables) || array_is_list($variables)) {
            throw new InvalidContract(sprintf('OpenAPI server URL "%s" uses variables but declares no variables object', $url));
        }
        foreach ($placeholders as $name) {
            $variable = $variables[$name] ?? null;
            if (!is_array($variable)) {
                throw new InvalidContract(sprintf('OpenAPI server URL "%s" uses undeclared variable "%s"', $url, $name));
            }
            $default = $variable['default'] ?? null;
            if (!is_string($default)) {
                throw new InvalidContract(sprintf('OpenAPI server variable "%s" must declare a string default', $name));
            }
            if (array_key_exists('enum', $variable)) {
                $enum = $variable['enum'];
                if (!is_array($enum) || $enum === [] || !array_is_list($enum)) {
                    throw new InvalidContract(sprintf('OpenAPI server variable "%s" enum must be a non-empty list', $name));
                }
                if (!in_array($default, $enum, strict: true)) {
                    throw new InvalidContract(sprintf('OpenAPI server variable "%s" default must be one of its enum values', $name));
                }
            }
            $url = str_replace('{' . $name . '}', $default, $url);
        }

        return $url;
    }

    /**
     * @return CompiledServer
     */
    private function compileServerUrl(string $url, string $original): array
    {
        if (preg_match('~^[A-Za-z][A-Za-z0-9+.\-]*+://~', $url) === 1) {
            $parts = parse_url($url);
            if ($parts === false || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
                throw new InvalidContract(sprintf('OpenAPI server URL "%s" has an unsupported form', $original));
            }
            $scheme = strtolower($parts['scheme'] ?? '');
            if (!in_array($scheme, ['http', 'https'], strict: true)) {
                throw new InvalidContract(sprintf('OpenAPI server URL "%s" uses unsupported scheme "%s"', $original, $scheme));
            }
            $host = strtolower($parts['host'] ?? '');
            if ($host === '') {
                throw new InvalidContract(sprintf('OpenAPI server URL "%s" must contain a host', $original));
            }

            return [
                'scheme' => $scheme,
                'host' => $host,
                'port' => $parts['port'] ?? null,
                'base' => $this->serverBase($parts['path'] ?? ''),
            ];
        }
        if (!str_starts_with($url, '/') || str_starts_with($url, '//') || str_contains($url, '?') || str_contains($url, '#')) {
            throw new InvalidContract(sprintf('OpenAPI server URL "%s" has an unsupported form', $original));
        }

        return ['scheme' => null, 'host' => null, 'port' => null, 'base' => $this->serverBase($url)];
    }

    /**
     * @return non-empty-string
     */
    private function serverBase(string $path): string
    {
        $base = rtrim($path, '/');

        return $base === '' ? '/' : $base;
    }
}
