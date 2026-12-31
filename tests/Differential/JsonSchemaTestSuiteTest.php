<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Tests\Differential;

use Composer\InstalledVersions;
use Rasuvaeff\OpenApiContract\InvalidContract;
use Rasuvaeff\OpenApiContract\SchemaCheck;
use Rasuvaeff\OpenApiContract\SchemaDialect;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * The official JSON Schema Test Suite, read as an OpenAPI 3.1 schema.
 *
 * `known-divergences.json` lists every case we answer differently: `accepted`
 * and `rejected` are wrong verdicts, `refused` is a schema we decline to
 * evaluate. The list must match exactly, so a new divergence is red, and so is
 * a fixed one that is still listed. An entry records what happens today; it
 * does not say that it is right. See the README next to the list.
 */
#[Test]
#[CoversNothing]
final class JsonSchemaTestSuiteTest
{
    private const string FIXTURES = __DIR__ . '/../fixtures/json-schema-test-suite';

    private const int DRAFT = 2020;

    /** Fixed in the backend since; the lowest supported version still has them. */
    private const array BEFORE_OPIS_2_6_3 = [
        'unevaluatedItems.json' => [
            'unevaluatedItems can see annotations from if without then and else (prefixItems) | valid in case if is evaluated' => 'rejected',
        ],
        'unevaluatedProperties.json' => [
            'unevaluatedProperties can see annotations from if without then and else | valid in case if is evaluated' => 'rejected',
        ],
    ];

    #[DataProvider('fileProvider')]
    public function divergesOnlyWhereItIsKnownTo(string $file): void
    {
        /** @var array<string, array<string, string>> $known */
        $known = self::read(self::FIXTURES . '/known-divergences.json', associative: true);

        $expected = $known[$file] ?? [];

        if (version_compare((string) InstalledVersions::getVersion('opis/json-schema'), '2.6.3', '<')) {
            $expected += self::BEFORE_OPIS_2_6_3[$file] ?? [];
        }

        $actual = self::divergences($file);
        ksort($expected);
        ksort($actual);

        Assert::same($actual, $expected);
    }

    public function theListNamesOnlyFilesOfTheSuite(): void
    {
        /** @var array<string, array<string, string>> $known */
        $known = self::read(self::FIXTURES . '/known-divergences.json', associative: true);

        Assert::same(array_diff(array_keys($known), self::files()), []);
    }

    /** @return iterable<string, array{string}> */
    public static function fileProvider(): iterable
    {
        foreach (self::files() as $file) {
            yield $file => [$file];
        }
    }

    /** @return list<string> */
    private static function files(): array
    {
        $files = [...glob(self::FIXTURES . '/tests/*.json'), ...glob(self::FIXTURES . '/tests/optional/*.json')];

        return array_map(static fn(string $path): string => substr($path, \strlen(self::FIXTURES . '/tests/')), $files);
    }

    /** @return array<string, string> */
    private static function divergences(string $file): array
    {
        $path = self::FIXTURES . '/tests/' . $file;
        /** @var array{tests: list<array{schema: array<string, mixed>|bool}>} $schemas */
        $schemas = self::read($path, associative: true);
        $check = new SchemaCheck();
        $divergences = [];

        foreach (self::read($path, associative: false)->tests as $index => $group) {
            $schema = $schemas['tests'][$index]['schema'];

            // SchemaCheck takes a Schema Object; a boolean schema has no array form.
            if (!\is_array($schema) || !self::appliesTo($group)) {
                continue;
            }

            foreach ($group->tests as $test) {
                if (!self::appliesTo($test)) {
                    continue;
                }

                try {
                    $accepted = $check->accepts($test->data, $schema, SchemaDialect::OpenApi31);
                } catch (InvalidContract) {
                    $divergences[$group->description . ' | ' . $test->description] = 'refused';

                    continue;
                }

                if ($accepted !== $test->valid) {
                    $divergences[$group->description . ' | ' . $test->description] = $accepted ? 'accepted' : 'rejected';
                }
            }
        }

        return $divergences;
    }

    /**
     * `compatibility` is a comma-separated list of conditions: `2019` means
     * that draft and later, `<=7` up to that draft, `=2020` that draft only.
     */
    private static function appliesTo(\stdClass $node): bool
    {
        foreach (explode(',', $node->compatibility ?? '3') as $condition) {
            $draft = (int) ltrim($condition, '<= ');
            $applies = match (true) {
                str_starts_with($condition, '<=') => self::DRAFT <= $draft,
                str_starts_with($condition, '=') => self::DRAFT === $draft,
                default => self::DRAFT >= $draft,
            };

            if (!$applies) {
                return false;
            }
        }

        return true;
    }

    private static function read(string $path, bool $associative): mixed
    {
        return json_decode((string) file_get_contents($path), $associative, flags: \JSON_THROW_ON_ERROR);
    }
}
