<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Compilation;

use Rasuvaeff\OpenApiContract\InvalidContract;

/**
 * Compiles the `security` of a document or an operation.
 *
 * @internal
 */
final readonly class SecurityRequirementCompiler
{
    /**
     * @param list<string> $securitySchemes
     * @return list<array<string, list<string>>>
     */
    public function compile(mixed $value, array $securitySchemes): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidContract('OpenAPI security must be a list of requirement objects');
        }
        /** @var list<mixed> $value */
        $result = [];
        foreach (array_keys($value) as $index) {
            /** @var mixed $requirementValue */
            $requirementValue = $value[$index];
            if (!is_array($requirementValue)) {
                throw new InvalidContract('OpenAPI security requirement must be an object');
            }
            if ($requirementValue !== [] && array_is_list($requirementValue)) {
                throw new InvalidContract('OpenAPI security requirement must be an object');
            }
            $requirement = $requirementValue;
            $normalized = [];
            /** @var mixed $scopes */
            foreach ($requirement as $name => $scopes) {
                if (!is_string($name) || $name === '' || !in_array($name, $securitySchemes, strict: true)) {
                    throw new InvalidContract(sprintf('OpenAPI security requirement references unknown scheme "%s"', (string) $name));
                }
                if (!is_array($scopes) || !array_is_list($scopes)) {
                    throw new InvalidContract(sprintf('OpenAPI security scopes for "%s" must be a list', $name));
                }
                /** @var mixed $scope */
                foreach ($scopes as $scope) {
                    if (!is_string($scope)) {
                        throw new InvalidContract(sprintf('OpenAPI security scopes for "%s" must contain strings', $name));
                    }
                }
                /** @var list<string> $scopes */
                $normalized[$name] = $scopes;
            }
            $result[] = $normalized;
        }

        return $result;
    }
}
