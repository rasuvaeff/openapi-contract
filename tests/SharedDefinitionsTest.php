<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Tests;

use Rasuvaeff\OpenApiContract\Contract;
use Rasuvaeff\OpenApiContract\Internal\Compilation\CheckedDefinitions;
use Rasuvaeff\OpenApiContract\Internal\Compilation\DeclaredShape;
use Rasuvaeff\OpenApiContract\Internal\Compilation\DocumentCompiler;
use Rasuvaeff\OpenApiContract\Internal\Compilation\MessageCompiler;
use Rasuvaeff\OpenApiContract\Internal\Compilation\OperationCompiler;
use Rasuvaeff\OpenApiContract\Internal\Compilation\ParameterCompiler;
use Rasuvaeff\OpenApiContract\Internal\Compilation\SchemaShape;
use Rasuvaeff\OpenApiContract\Internal\Compilation\SecurityRequirementCompiler;
use Rasuvaeff\OpenApiContract\Internal\Compilation\ServerCompiler;
use Rasuvaeff\OpenApiContract\Internal\Schema\Backend\Loader;
use Rasuvaeff\OpenApiContract\Internal\Schema\SchemaValidator;
use Rasuvaeff\OpenApiContract\InvalidContract;
use Rasuvaeff\OpenApiContract\SchemaDialect;
use Rasuvaeff\OpenApiContract\SchemaDirection;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * Definitions are compiled once for all the schemas that carry them. Every
 * test here offers one validator several schemas and expects each to be
 * judged as if it were alone.
 */
#[Test]
#[Covers(SchemaValidator::class)]
#[Covers(Loader::class)]
#[Covers(CheckedDefinitions::class)]
#[Covers(DocumentCompiler::class)]
#[Covers(DeclaredShape::class)]
#[Covers(MessageCompiler::class)]
#[Covers(OperationCompiler::class)]
#[Covers(ParameterCompiler::class)]
#[Covers(SchemaShape::class)]
#[Covers(SecurityRequirementCompiler::class)]
#[Covers(ServerCompiler::class)]
final class SharedDefinitionsTest
{
    public function aNameMeansWhatItsOwnSchemaSays(): void
    {
        $validator = new SchemaValidator();
        $strings = $this->itemSchema(['type' => 'string']);
        $integers = $this->itemSchema(['type' => 'integer']);

        foreach ([1, 2] as $_) {
            Assert::true($this->accepts($validator, 'x', $strings));
            Assert::false($this->accepts($validator, 1, $strings));
            Assert::true($this->accepts($validator, 1, $integers));
            Assert::false($this->accepts($validator, 'x', $integers));
        }
    }

    public function aDefinitionMissingFromTheSchemaIsNotBorrowed(): void
    {
        $validator = new SchemaValidator();
        Assert::true($this->accepts($validator, 'x', $this->itemSchema(['type' => 'string'])));

        // the same root as above, over a definition that is known as well
        $direct = ['type' => 'object', 'properties' => ['v' => ['$ref' => '#/$defs/Item']], '$defs' => ['Other' => ['type' => 'string']]];
        Assert::true($this->accepts($validator, 'x', ['properties' => ['v' => ['$ref' => '#/$defs/Other']], '$defs' => $direct['$defs']]));
        $chained = ['properties' => ['v' => ['$ref' => '#/$defs/Link']], '$defs' => ['Link' => ['$ref' => '#/$defs/Item']]];

        foreach ([$direct, $chained, $direct, $chained] as $schema) {
            $this->assertRefused($validator, 'x', $schema, 'Unresolved reference');
        }
    }

    /** The definition known from a complete schema is refused in one that lacks what it refers to. */
    public function aKnownDefinitionStillNeedsItsOwn(): void
    {
        $validator = new SchemaValidator();
        $defs = ['Link' => ['$ref' => '#/$defs/Item'], 'Item' => ['type' => 'string']];
        $schema = ['properties' => ['v' => ['$ref' => '#/$defs/Link']], '$defs' => $defs];
        Assert::false($this->accepts($validator, 1, $schema));

        unset($schema['$defs']['Item']);

        $this->assertRefused($validator, 'x', $schema, 'Unresolved reference');
    }

    public function everyReferenceOfASchemaIsLookedFor(): void
    {
        $validator = new SchemaValidator();
        Assert::true($this->accepts($validator, 'x', $this->itemSchema(['type' => 'string'])));
        $known = ['$ref' => '#/$defs/Here'];
        $missing = ['$ref' => '#/$defs/Item'];

        foreach ([['v' => $missing, 'w' => $known], ['w' => $known, 'v' => $missing]] as $properties) {
            $this->assertRefused($validator, 'x', ['properties' => $properties, '$defs' => ['Here' => ['type' => 'string']]], 'Unresolved reference');
        }
    }

    public function twoSchemasOverTheSameDefinitionsStayTwo(): void
    {
        $validator = new SchemaValidator();
        $open = $this->itemSchema(['type' => 'string']);
        $closed = [...$open, 'required' => ['w']];

        foreach ([1, 2] as $_) {
            Assert::true($this->accepts($validator, 'x', $open));
            Assert::false($this->accepts($validator, 'x', $closed));
        }
    }

    public function aRefusalInTheRootOfASchemaWithDefinitions(): void
    {
        $schema = $this->itemSchema(['type' => 'string']);
        $schema['properties']['w'] = ['type' => 'string', 'pattern' => '('];

        $this->expectRefusal(static fn() => (new SchemaValidator())->compile($schema, SchemaDialect::OpenApi31, SchemaDirection::Request), 'pattern');
    }

    public function aRefusedDefinitionIsRefusedAgain(): void
    {
        $validator = new SchemaValidator();
        $schema = $this->itemSchema(['type' => 'string', 'pattern' => '(']);

        foreach ([1, 2, 3] as $_) {
            $this->assertRefused($validator, 'x', $schema, 'pattern');
        }
        Assert::false($this->accepts($validator, 1, $this->itemSchema(['type' => 'string'])));
    }

    /** @param array<string, mixed> $schema */
    #[DataProvider('otherReferenceProvider')]
    public function referencesOfAnotherFormKeepTheirMeaning(array $schema, mixed $valid, mixed $invalid): void
    {
        $validator = new SchemaValidator();

        foreach ([1, 2] as $_) {
            Assert::true($validator->isValid($valid, $schema, SchemaDialect::OpenApi31));
            Assert::false($validator->isValid($invalid, $schema, SchemaDialect::OpenApi31));
        }
    }

    public static function otherReferenceProvider(): iterable
    {
        $defs = ['Item' => ['type' => 'object', 'properties' => ['n' => ['type' => 'integer']]]];
        yield 'the root' => [
            ['properties' => ['child' => ['$ref' => '#'], 'v' => ['type' => 'integer']], '$defs' => $defs],
            json_decode('{"child":{"v":1}}'), json_decode('{"child":{"v":"x"}}'),
        ];
        yield 'inside a definition' => [
            ['properties' => ['v' => ['$ref' => '#/$defs/Item/properties/n']], '$defs' => $defs],
            json_decode('{"v":1}'), json_decode('{"v":"x"}'),
        ];
        yield 'a property of the root' => [
            ['properties' => ['a' => ['type' => 'integer'], 'b' => ['$ref' => '#/properties/a']], '$defs' => $defs],
            json_decode('{"b":1}'), json_decode('{"b":"x"}'),
        ];
        yield 'a boolean definition' => [
            ['properties' => ['v' => ['$ref' => '#/$defs/Never']], '$defs' => ['Never' => false]],
            json_decode('{}'), json_decode('{"v":1}'),
        ];
        yield 'an empty definition' => [
            ['required' => ['v'], 'properties' => ['v' => ['$ref' => '#/$defs/Any']], '$defs' => ['Any' => []]],
            json_decode('{"v":1}'), json_decode('{}'),
        ];
        yield 'a name with separators, escaped' => [
            ['properties' => ['v' => ['$ref' => '#/$defs/dir~1a.json:It~0em']], '$defs' => ['dir/a.json:It~em' => ['type' => 'integer']]],
            json_decode('{"v":1}'), json_decode('{"v":"x"}'),
        ];
        yield 'a percent-encoded name' => [
            ['properties' => ['v' => ['$ref' => '#/%24defs/two%20words']], '$defs' => ['two words' => ['type' => 'integer']]],
            json_decode('{"v":1}'), json_decode('{"v":"x"}'),
        ];
        yield 'a numeric name' => [
            ['properties' => ['v' => ['$ref' => '#/$defs/2020']], '$defs' => ['2020' => ['type' => 'integer']]],
            json_decode('{"v":1}'), json_decode('{"v":"x"}'),
        ];
    }

    public function aDefinitionIsReadInTheDirectionOfItsSchema(): void
    {
        $validator = new SchemaValidator();
        $schema = $this->itemSchema(['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer', 'readOnly' => true]]]);
        $value = (object) ['v' => new \stdClass()];

        foreach ([1, 2] as $_) {
            Assert::true($validator->isValid($value, $schema, SchemaDialect::OpenApi31, SchemaDirection::Request));
            Assert::false($validator->isValid($value, $schema, SchemaDialect::OpenApi31, SchemaDirection::Response));
        }
    }

    public function aDefinitionIsReadInTheDialectOfItsSchema(): void
    {
        $validator = new SchemaValidator();
        $schema = $this->itemSchema(['type' => 'integer', 'nullable' => true]);

        Assert::true($validator->isValid((object) ['v' => null], $schema, SchemaDialect::OpenApi30));
        $this->assertRefused($validator, 2, $schema, 'nullable');
    }

    public function aValueThatCannotBeEncodedInADefinitionIsRefused(): void
    {
        $this->assertRefused(new SchemaValidator(), 1, $this->itemSchema(['enum' => [NAN]]), 'Inf and NaN');
    }

    /** One level deeper than the whole schema may be, in a definition as anywhere else. */
    public function aDefinitionCountsTowardsTheNestingLimit(): void
    {
        $nested = static function (int $levels): array {
            $data = [];
            for ($level = 1; $level < $levels; ++$level) {
                $data = [$data];
            }

            return ['default' => $data];
        };
        $contract = static fn(array $body): Contract => Contract::fromArray([
            'openapi' => '3.1.0',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => ['/a' => ['get' => ['responses' => ['200' => ['description' => '', 'content' => ['application/json' => [
                'schema' => ['$ref' => '#/$defs/Deep', '$defs' => ['Deep' => $body]],
            ]]]]]]],
        ]);

        // the schema, `$defs` and the definition itself take three of 512
        Assert::count($contract($nested(509))->operations(), 1);

        $this->expectRefusal(static fn() => $contract($nested(510)), 'cannot be encoded for validation: Maximum stack depth exceeded');
    }

    /** A definition seen before is skipped; the one after it, and another body under its name, are not. */
    public function everyDefinitionOfADocumentIsChecked(): void
    {
        $contract = static function (array ...$definitions): Contract {
            $paths = [];
            foreach ($definitions as $index => $defs) {
                $paths['/' . $index] = ['get' => ['responses' => ['200' => ['description' => '', 'content' => ['application/json' => ['schema' => ['$defs' => $defs]]]]]]];
            }

            return Contract::fromArray(['openapi' => '3.1.0', 'info' => ['title' => 't', 'version' => '1'], 'paths' => $paths]);
        };
        $fine = ['Item' => ['type' => 'string']];

        Assert::count($contract($fine, $fine)->operations(), 2);
        $this->expectRefusal(static fn() => $contract($fine, [...$fine, 'Next' => ['allOf' => 'x']]), 'allOf of $defs "Next" of ');
        $this->expectRefusal(static fn() => $contract($fine, ['Item' => ['allOf' => 'x']]), 'allOf of $defs "Item" of ');
        $this->expectRefusal(static fn() => $contract($fine, ['Item' => ['enum' => [NAN]]]), 'cannot be encoded for validation');
    }

    /**
     * What the sharing is for: thirty schemas over the same definitions cost
     * about what one does, not thirty times as much.
     */
    public function memoryDoesNotGrowWithEverySchemaThatCarriesTheDefinitions(): void
    {
        $defs = [];
        for ($i = 0; $i < 60; ++$i) {
            $properties = ['next' => ['$ref' => '#/$defs/D' . ($i + 1) % 60]];
            for ($p = 0; $p < 10; ++$p) {
                $properties['p' . $p] = ['type' => 'string', 'maxLength' => $i * 10 + $p + 1];
            }
            $defs['D' . $i] = ['type' => 'object', 'properties' => $properties];
        }
        $validator = new SchemaValidator();
        $grow = function (int $from, int $to) use ($validator, $defs): int {
            gc_collect_cycles();
            $before = memory_get_usage();
            for ($i = $from; $i < $to; ++$i) {
                $validator->compile(
                    ['type' => 'object', 'properties' => ['m' . $i => ['$ref' => '#/$defs/D' . $i]], '$defs' => $defs],
                    SchemaDialect::OpenApi31,
                    SchemaDirection::Response,
                );
            }

            gc_collect_cycles();

            return memory_get_usage() - $before;
        };

        $first = $grow(0, 1);
        $rest = $grow(1, 31);
        $again = $grow(0, 31);

        Assert::true($rest < $first, sprintf('30 more schemas took %d bytes, the first one %d', $rest, $first));
        Assert::true($again < 4096, sprintf('Compiling the same schemas again took %d bytes', $again));
        Assert::same(
            array_map(
                static fn($failure): string => implode('.', $failure->path) . ' ' . $failure->keyword,
                $validator->failures(json_decode('{"m3":{"next":{"p0":1}}}'), ['type' => 'object', 'properties' => ['m3' => ['$ref' => '#/$defs/D3']], '$defs' => $defs], SchemaDialect::OpenApi31, SchemaDirection::Response),
            ),
            ['m3.next.p0 type'],
        );
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function itemSchema(array $item): array
    {
        return ['type' => 'object', 'properties' => ['v' => ['$ref' => '#/$defs/Item']], '$defs' => ['Item' => $item]];
    }

    /** @param array<string, mixed> $schema */
    private function accepts(SchemaValidator $validator, mixed $value, array $schema): bool
    {
        return $validator->isValid((object) ['v' => $value], $schema, SchemaDialect::OpenApi31);
    }

    /** @param array<string, mixed> $schema */
    private function assertRefused(SchemaValidator $validator, mixed $value, array $schema, string $message): void
    {
        $this->expectRefusal(fn() => $this->accepts($validator, $value, $schema), $message);
    }

    private function expectRefusal(\Closure $action, string $message): void
    {
        try {
            $action();
        } catch (InvalidContract $exception) {
            Assert::string($exception->getMessage())->contains($message);

            return;
        }
        Assert::fail('The schema was accepted');
    }
}
