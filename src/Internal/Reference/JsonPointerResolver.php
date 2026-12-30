<?php

declare(strict_types=1);

namespace Rasuvaeff\OpenApiContract\Internal\Reference;

use Rasuvaeff\OpenApiContract\Internal\Exception\UnsupportedReference;
use Rasuvaeff\OpenApiContract\InvalidContract;
use Rasuvaeff\OpenApiContract\SchemaDialect;

/**
 * Resolves same-document fragment references, and — when a DocumentGraph is
 * attached — relative file references inside the graph root, under explicit
 * shared work limits.
 *
 * @internal
 */
final class JsonPointerResolver
{
    /**
     * Keywords that assert nothing about an instance, plus the two OAS reads
     * directionally. They are lifted to the top of a merged Schema Object so a
     * `$ref` carrying assertion siblings still reads as one declaration to
     * everything that looks at a schema without evaluating it — the
     * directional rewrite, and the parameter decoder deciding whether a wire
     * value is a scalar, a list or an object.
     */
    private const array SCHEMA_ANNOTATIONS = [
        '$comment',
        'default',
        'deprecated',
        'description',
        'example',
        'examples',
        'externalDocs',
        'readOnly',
        'title',
        'writeOnly',
        'xml',
    ];

    /**
     * Assertions lifted from the *referenced* schema alongside them. Asserting
     * one of these twice asserts nothing new — the referenced schema is a
     * member of the conjunction already — but the decoder reads them off the
     * top of the node, and a value decoded as the wrong shape fails a check it
     * should have passed.
     */
    private const array SCHEMA_DECODING_KEYWORDS = ['type', 'items', 'properties'];

    /**
     * Keywords of a Schema Object whose value is the document author's data,
     * not a schema: `$ref` there is a member of a payload, and resolving it
     * either refuses a legal document or replaces the author's value with a
     * piece of the document.
     *
     * @var list<string>
     */
    private const array SCHEMA_DATA_KEYWORDS = ['const', 'default', 'enum', 'example', 'examples', 'dependentRequired'];

    /**
     * The same, outside a Schema Object: the `example` a Parameter, Header or
     * Media Type Object declares, and the `value` of an Example Object. The
     * Example Object itself is still resolved — `examples: {sample: {$ref:
     * '#/components/examples/Sample'}}` is a reference and means one.
     *
     * @var list<string>
     */
    private const array DATA_KEYWORDS = ['example', 'value'];

    /** What OAS 3.2 added to them on the Example Object. */
    private const string EXAMPLE_DATA_KEYWORD = 'dataValue';

    /**
     * An absolute URI, the only `$self` a reference can be compared with as
     * written: a relative one names a document only through its own base.
     */
    private const string ABSOLUTE_URI = '~^[A-Za-z][A-Za-z0-9+.\-]*+:~';

    /**
     * The keywords a deferred reference carries beside its `$ref`, read off
     * the top of the node by the wire decoders: `ParameterKind` comes from
     * `type`, and a multipart part's default content type from `format`.
     * `nullable` belongs to `type`: OAS 3.0 reads the two as one assertion,
     * and `type` alone beside the `$ref` refuses the `null` the def accepts.
     * All are scalars, all are the target's own, and a deferring reference
     * conjoins with the def it names — so carrying them asserts nothing the
     * def does not already assert. Maps (`properties`, `items`) stay out:
     * they are what the deferral exists not to copy.
     *
     * @var array<string, null>
     */
    private const array DEFERRED_SHAPE_KEYWORDS = ['type' => null, 'nullable' => null, 'format' => null];

    /**
     * How deep inside a Schema Object a `$ref` must sit before a component
     * this schema has already resolved may be deferred to `$defs`. The wire
     * decoders read `properties`, `items` and `additionalProperties` off the
     * root and its direct members — a property schema and the root's own
     * `items` sit at depths 1 and 2 of the walk below — and a deferred node
     * carries only {@see DEFERRED_SHAPE_KEYWORDS}. Depth 3 is one level
     * below everything they read: `type` and `format` are all that is asked
     * of a node there.
     */
    private const int SHARED_DEFER_DEPTH = 3;

    private int $resolvedNodes = 0;

    /**
     * The reference targets on the current resolution path, innermost last,
     * a reference back to one of them is a cycle.
     *
     * @var array<string, true>
     */
    private array $path = [];

    /**
     * The targets this resolver has already resolved, keyed by target, in
     * their materialized form — the memory of the shared-component rule.
     * One resolver compiles one document, so the memory is the document's:
     * the first resolution of a component is kept whole and reused for
     * every further use in every Schema Object, and a large component is
     * resolved — and stored — once per document, not once per path that
     * reaches it. PHP shares the reused arrays until they are written, so
     * the reuse costs a reference where it is not deferred.
     *
     * @var array<string, array<array-key, mixed>>
     */
    private array $shared = [];

    /**
     * The `$defs` names handed out so far, each with the target it stands
     * for. One name means one target for the whole document.
     *
     * @var array<string, string>
     */
    private array $defTargets = [];

    /**
     * The defs a remembered resolution names in turn, by def name; read off
     * the materialized body once per document.
     *
     * @var array<string, list<string>>
     */
    private array $defReferences = [];

    /**
     * @param array<string, mixed> $document
     */
    public function __construct(
        private readonly array $document,
        private readonly SchemaDialect $dialect = SchemaDialect::OpenApi31,
        private readonly int $maximumReferenceDepth = 32,
        private readonly int $maximumResolvedNodes = 100_000,
        private readonly ?DocumentGraph $graph = null,
    ) {
        if ($maximumReferenceDepth < 1) {
            throw new \InvalidArgumentException('Maximum reference depth must be positive');
        }
        if ($maximumResolvedNodes < 1) {
            throw new \InvalidArgumentException('Maximum resolved nodes must be positive');
        }
    }

    /**
     * @param array<array-key, mixed> $node
     * @param bool $inSchema whether the node sits in a Schema Object position;
     *        `$ref` means different things there and in a Reference Object one
     *
     * @return array<array-key, mixed>
     */
    public function resolve(
        array $node,
        int $referenceDepth = 0,
        bool $inSchema = false,
    ): array {
        $file = $this->graph?->entryPath() ?? '';
        $resolved = $inSchema
            ? $this->resolveSchema($node, $file, $referenceDepth)
            : $this->resolveIn($node, $file, $referenceDepth, inSchema: false);
        if ($resolved instanceof DeferredReference) {
            // Outside a schema nothing is deferred, and a schema root that
            // is one has been refused by resolveSchema() already.
            throw new \LogicException('A deferred reference escaped its schema');
        }

        return $resolved;
    }

    /**
     * Resolves one Schema Object root: the node a `schema` key introduces, or
     * the node {@see resolve()} was told is one. A schema is where a
     * reference may legally reach back to a schema still being resolved — a
     * tree's `children` are trees — and inlining cannot express that, so the
     * members of every cycle met below the root are collected as its `$defs`
     * and the back-references become local `$ref`s into them, the form the
     * validation backend evaluates natively.
     *
     * A schema is also where the same component is reached along more than
     * one branch — a diamond, the shape a large `components` section is —
     * and inlining copies it once per branch, so the copies multiply along
     * the depth. The first resolution of a component — in this Schema
     * Object or an earlier one — is kept for the whole document, and every
     * further use below the decoder horizon ({@see SHARED_DEFER_DEPTH})
     * becomes a local `$ref` to a `$defs` member holding it. A Schema
     * Object without a cycle and without a shared component compiles
     * exactly as before: no `$defs` appears.
     *
     * @param array<array-key, mixed> $node
     *
     * @return array<array-key, mixed>
     */
    private function resolveSchema(array $node, string $file, int $referenceDepth): array
    {
        $resolved = $this->resolveIn($node, $file, $referenceDepth, inSchema: true, schemaDepth: 0);
        if ($resolved instanceof DeferredReference) {
            // `A: {$ref: B}`, `B: {$ref: A}` — a cycle with no schema in it
            // anywhere. Nothing to defer to, and nothing to evaluate.
            throw new InvalidContract(sprintf('OpenAPI $ref "%s" in %s resolves to nothing but a reference to itself', $resolved->reference, $this->label($file)));
        }
        $references = [];
        $resolved = $this->materialize($resolved, $references);
        $defs = $this->reachableDefs(array_keys($references));
        if ($defs === []) {
            return $resolved;
        }
        /** @var array<array-key, mixed> $existing */
        $existing = is_array($resolved['$defs'] ?? null) ? $resolved['$defs'] : [];
        $resolved['$defs'] = array_replace($existing, $defs);

        return $resolved;
    }

    /**
     * Every def the names reach, through the bodies of the defs themselves.
     * Asked once the whole Schema Object is resolved, and answered from the
     * document's memory rather than from what was collected on the way: a
     * member of a cycle finishes before the schema the cycle started from,
     * so at that moment the def it refers back to does not exist yet.
     *
     * @param list<string> $names
     *
     * @return array<string, array<array-key, mixed>>
     */
    private function reachableDefs(array $names): array
    {
        $defs = [];
        while ($names !== []) {
            $name = array_shift($names);
            $target = $this->defTargets[$name] ?? null;
            if ($target === null || isset($defs[$name])) {
                // A name this resolver did not hand out is the document's own.
                continue;
            }
            $body = $this->shared[$target] ?? null;
            if ($body === null) {
                // The target never became a schema: a ring of bare references
                // below the root, the shape resolveSchema() refuses at it.
                throw new InvalidContract(sprintf('OpenAPI schema "%s" resolves to nothing but a reference to itself', $name));
            }
            $defs[$name] = $body;
            if (!isset($this->defReferences[$name])) {
                $references = [];
                $this->materialize($body, $references);
                $this->defReferences[$name] = array_keys($references);
            }
            array_push($names, ...$this->defReferences[$name]);
        }

        return $defs;
    }

    /**
     * @param array<array-key, mixed> $node
     * @param int $schemaDepth how many array levels below the Schema Object
     *        root this node sits at — the root itself is 0. A reference is
     *        resolved in place, so a target body inherits the depth of the
     *        `$ref` that named it.
     *
     * @return array<array-key, mixed>|DeferredReference
     */
    private function resolveIn(
        array $node,
        string $file,
        int $referenceDepth,
        bool $inSchema,
        int $schemaDepth = 0,
    ): array|DeferredReference {
        if (++$this->resolvedNodes > $this->maximumResolvedNodes) {
            throw new InvalidContract(sprintf(
                'OpenAPI document exceeds the reference-resolution budget of %d nodes',
                $this->maximumResolvedNodes,
            ));
        }

        if (!array_key_exists('$ref', $node)) {
            return $this->resolveMembers($node, $file, $referenceDepth, $inSchema, $schemaDepth);
        }
        if ($inSchema && is_string($node['$ref']) && str_starts_with($node['$ref'], '#/$defs/')) {
            // A local reference into the schema's own `$defs` is what this
            // resolver emits for a cycle, and what the backend resolves; a
            // compiled schema handed back for a second pass keeps it. No
            // OpenAPI document has a `$defs` at its root for one to reach.
            return $this->resolveMembers($node, $file, $referenceDepth, $inSchema, $schemaDepth);
        }

        [$targetFile, $fragment, $reference] = $this->target($node['$ref'], $file);
        $target = $targetFile . $fragment;
        $siblings = $node;
        unset($siblings['$ref']);
        if ($siblings !== [] && $this->dialect !== SchemaDialect::OpenApi30) {
            // Under 3.0 the siblings are ignored whole, references inside
            // them included; under 3.1 they are kept, so they are resolved.
            $siblings = $this->resolveMembers($siblings, $file, $referenceDepth, $inSchema, $schemaDepth);
        }

        if (array_key_exists($target, $this->path)) {
            // Seen before the depth is charged: a cycle is a shape, not a
            // runaway, and the depth budget is for the chain that never
            // comes back.
            if (!$inSchema) {
                // A Path Item, Response or Parameter that refers back to
                // itself has no meaning the object model can carry, and
                // nothing downstream could evaluate it lazily.
                throw new InvalidContract(sprintf('Circular $ref "%s" outside a schema in %s', $reference, $this->label($file)));
            }

            return $this->merge($siblings, $this->defer($reference, $targetFile, $fragment, $file), $inSchema);
        }
        if (array_key_exists($target, $this->shared) && $inSchema) {
            // A component this document has resolved already: reached again,
            // and the second reach is where inlining starts to multiply. The
            // first resolution is reused — never resolved a second time —
            // and below the decoder horizon it is a `$defs` member
            // referenced from this use, the same form a cycle's
            // back-reference takes. Above that horizon the reuse stays the
            // inline the first resolution produced, because the wire
            // decoders read maps there that a deferred node does not carry.
            $resolved = $this->shared[$target];
            if ($schemaDepth >= self::SHARED_DEFER_DEPTH) {
                return $this->merge($siblings, new DeferredReference(
                    $reference,
                    $this->defName($targetFile, $fragment),
                    array_intersect_key($resolved, self::DEFERRED_SHAPE_KEYWORDS),
                ), $inSchema);
            }

            return $this->merge($siblings, $resolved, $inSchema);
        }
        if (array_key_exists($target, $this->shared)) {
            // A Reference Object this document has resolved already. Nothing
            // is deferred outside a schema, so reuse the resolved object.
            return $this->merge($siblings, $this->shared[$target], $inSchema);
        }
        if (++$referenceDepth > $this->maximumReferenceDepth) {
            throw new InvalidContract('OpenAPI $ref chain is too deep');
        }

        $this->path[$target] = true;

        try {
            $resolved = $this->resolveIn($this->lookup($targetFile, $fragment, $reference, $file), $targetFile, $referenceDepth, $inSchema, $schemaDepth);
        } finally {
            unset($this->path[$target]);
        }
        if (is_array($resolved)) {
            // Stored materialized — no deferred reference left inside — so
            // that every later Schema Object reusing it walks a tree whose
            // materialize() pass is a comparison and not a copy.
            $this->shared[$target] = $this->materialize($resolved);
        }

        return $this->merge($siblings, $resolved, $inSchema);
    }

    /**
     * @param array<array-key, mixed> $node
     *
     * @return array<array-key, mixed>
     */
    private function resolveMembers(array $node, string $file, int $referenceDepth, bool $inSchema, int $schemaDepth): array
    {
        $discriminated = $inSchema && $this->isDiscriminated($node);
        /** @var mixed $value */
        foreach ($node as $key => $value) {
            if (!is_array($value) || $this->isData($key, $inSchema)) {
                continue;
            }
            if ($discriminated && ($key === 'oneOf' || $key === 'anyOf') && array_is_list($value)) {
                $node[$key] = $this->resolveBranches($value, $file, $referenceDepth, $schemaDepth + 2);

                continue;
            }
            // A Schema Object is entered through a `schema` key — or, from
            // 3.2, an `itemSchema` one — and never left: everything below
            // one is a schema too.
            $node[$key] = !$inSchema && ($key === 'schema' || ($key === 'itemSchema' && $this->dialect === SchemaDialect::OpenApi32))
                ? $this->resolveSchema($value, $file, $referenceDepth)
                : $this->resolveIn($value, $file, $referenceDepth, $inSchema, $schemaDepth + 1);
        }

        return $node;
    }

    /**
     * Whether a Schema Object declares a `discriminator` its `oneOf`/`anyOf`
     * branches are chosen among.
     *
     * @param array<array-key, mixed> $node
     */
    private function isDiscriminated(array $node): bool
    {
        /** @var mixed $discriminator */
        $discriminator = $node['discriminator'] ?? null;

        return is_array($discriminator) && is_string($discriminator['propertyName'] ?? null);
    }

    /**
     * The branches of a discriminated union, each `$ref` among them kept as
     * the reference it is. A `discriminator` names its branches — through
     * its `mapping`, or implicitly by component name — and a branch inlined
     * where it was first met has no name left for the value to be matched
     * against: the diagnostics that follow the discriminator to one branch
     * could never find it. So a referenced branch is deferred to `$defs`
     * whatever its depth, the form a cycle's back-reference and a shared
     * component already take, and the local `$ref` it becomes carries the
     * component's name. A branch written inline stays inline. The backend
     * evaluates both forms alike, and nothing the wire decoders read sits
     * inside a branch.
     *
     * @param list<mixed> $branches
     *
     * @return list<mixed>
     */
    private function resolveBranches(array $branches, string $file, int $referenceDepth, int $schemaDepth): array
    {
        /** @var mixed $branch */
        foreach ($branches as $index => $branch) {
            if (!is_array($branch)) {
                continue;
            }
            /** @var mixed $reference */
            $reference = $branch['$ref'] ?? null;
            if (!is_string($reference) || str_starts_with($reference, '#/$defs/')) {
                $branches[$index] = $this->resolveIn($branch, $file, $referenceDepth, inSchema: true, schemaDepth: $schemaDepth);

                continue;
            }
            [$targetFile, $fragment] = $this->target($reference, $file);
            $siblings = $branch;
            unset($siblings['$ref']);
            if ($siblings !== [] && $this->dialect !== SchemaDialect::OpenApi30) {
                $siblings = $this->resolveMembers($siblings, $file, $referenceDepth, inSchema: true, schemaDepth: $schemaDepth);
            }
            $target = $this->resolveIn(['$ref' => $reference], $file, $referenceDepth, inSchema: true, schemaDepth: $schemaDepth);
            if (is_array($target)) {
                // Resolved and remembered under its target — the def is that
                // memory, so the branch costs a reference and not a copy.
                $target = new DeferredReference($reference, $this->defName($targetFile, $fragment), array_intersect_key($target, self::DEFERRED_SHAPE_KEYWORDS));
            }
            $branches[$index] = $this->merge($siblings, $target, inSchema: true);
        }

        return $branches;
    }

    /**
     * A reference back to a schema on the resolution path: what stands in
     * its place until the Schema Object root is done, when
     * {@see materialize()} turns it into `{$ref: '#/$defs/<name>'}`. The
     * target's `type` and `format` are read now, unresolved, and carried on
     * the node, so the wire decoders can still tell a list from a scalar and
     * a binary part from a text one off the top of it; `items` and
     * `properties` are not, because unresolved they would bring the
     * document's own `$ref`s into a compiled schema. Nothing is lost by
     * that: a deferred node only ever sits below the members the decoders
     * read maps off — a form or multipart body has one level of parts —
     * while the backend, which follows the reference, judges the whole
     * value. A `deepObject` is read deeper, and its decoder follows the
     * reference too.
     */
    private function defer(string $reference, string $targetFile, string $fragment, string $file): DeferredReference
    {
        $body = $this->lookup($targetFile, $fragment, $reference, $file);

        return new DeferredReference(
            $reference,
            $this->defName($targetFile, $fragment),
            array_intersect_key($body, self::DEFERRED_SHAPE_KEYWORDS),
        );
    }

    /**
     * Replaces every {@see DeferredReference} below the node with the local
     * `$ref` it stands for, and notes the def names the node refers to — by
     * the references replaced here and by the ones a reused body already
     * carries.
     *
     * @param array<array-key, mixed> $node
     * @param array<string, true> $references
     * @param-out array<string, true> $references
     *
     * @return array<array-key, mixed>
     */
    private function materialize(array $node, array &$references = []): array
    {
        /** @var mixed $value */
        foreach ($node as $key => $value) {
            if ($value instanceof DeferredReference) {
                $references[$value->name] = true;
                $node[$key] = $value->toSchema();
            } elseif (is_array($value)) {
                $materialized = $this->materialize($value, $references);
                // A subtree no deferred reference lives in comes back as the
                // same array, and assigning it would only force the copy the
                // sharing exists to avoid: a document-wide component is
                // walked once per Schema Object that references it, and the
                // walk has to stay a comparison.
                if ($materialized !== $value) {
                    $node[$key] = $materialized;
                }
            } elseif ($key === '$ref' && is_string($value) && str_starts_with($value, '#/$defs/')) {
                $references[str_replace(['~1', '~0'], ['/', '~'], substr($value, strlen('#/$defs/')))] = true;
            }
        }

        return $node;
    }

    /**
     * The `$defs` name of a target: its JSON Pointer with the `/` separators
     * spelled as `.` (`#/components/schemas/Node` → `components.schemas.Node`),
     * prefixed by the file it lives in and a `:` when that is not the entry
     * document (`a.json:Node`). Deterministic, and the same name wherever
     * the target is reached from, so two cycles through one schema share a
     * single def. The name is what a consumer sees on the compiled
     * operation; `#` is kept out of it because the local `$ref` that names
     * it is a URI fragment. Two targets can spell one name (`…/Foo/items`
     * and a component called `Foo.items`); the later one is numbered.
     */
    private function defName(string $targetFile, string $fragment): string
    {
        $name = str_replace('/', '.', substr($fragment, 2));
        if ($this->graph instanceof DocumentGraph && $targetFile !== $this->graph->entryPath()) {
            $name = $this->graph->displayPath($targetFile) . ':' . $name;
        }

        $base = $name === '' ? 'document' : $name;
        $name = $base;
        $target = $targetFile . $fragment;
        for ($number = 2; ($this->defTargets[$name] ?? $target) !== $target; ++$number) {
            $name = $base . '-' . $number;
        }
        $this->defTargets[$name] = $target;

        return $name;
    }

    /**
     * What a node with a `$ref` means once the reference is resolved. The
     * answer differs along two axes, and reading every node by the 3.1 Schema
     * Object rule made the other three wrong in the fail-open direction — a
     * sibling `type` replaced the referenced constraint instead of being
     * ignored or applied on top of it.
     *
     * | | 3.0 | 3.1 |
     * |---|---|---|
     * | Reference Object | siblings ignored | siblings ignored, `summary`/`description` override |
     * | Schema Object | siblings ignored (JSON Reference) | siblings apply *in addition* (2020-12 applicator) |
     *
     * The 3.1 Schema Object case is a conjunction, not an override, so it
     * compiles to `allOf` — with the referenced schema whole in one member and
     * the asserting siblings in the other. Annotations and the keywords the
     * decoder reads are lifted to the top so the node still looks like one
     * schema to everything that inspects it without evaluating it.
     *
     * @param array<array-key, mixed> $siblings the node without its `$ref`, members resolved
     * @param array<array-key, mixed>|DeferredReference $resolved
     *
     * @return array<array-key, mixed>|DeferredReference
     */
    private function merge(array $siblings, array|DeferredReference $resolved, bool $inSchema): array|DeferredReference
    {
        if ($this->dialect === SchemaDialect::OpenApi30 || $siblings === []) {
            // OAS 3.0.4: "This object cannot be extended with additional
            // properties, and any properties added SHALL be ignored" — and a
            // 3.0 Schema Object holds a Reference Object, not a 2020-12 schema.
            return $resolved;
        }
        if (!$inSchema) {
            if ($resolved instanceof DeferredReference) {
                throw new \LogicException('Only a schema reference is deferred');
            }

            // Both are carried wherever a Reference Object appears, including
            // the types that have no `summary` field of their own — the
            // specification says the override "has no effect" there, and it
            // has none here either: nothing downstream reads the key, and
            // telling those types apart would mean teaching the resolver the
            // whole object model to change nothing.
            return [...$resolved, ...array_intersect_key($siblings, ['summary' => null, 'description' => null])];
        }
        $annotations = array_intersect_key($siblings, array_flip(self::SCHEMA_ANNOTATIONS));
        $assertions = array_diff_key($siblings, $annotations);
        if ($resolved instanceof DeferredReference) {
            // Only a schema defers. The body is still being resolved, so
            // nothing can be lifted off it but the `type` the deferred node
            // already carries; the siblings are a conjunction with it as
            // with any other 3.1 schema reference.
            return $assertions === []
                ? new DeferredReference($resolved->reference, $resolved->name, [...$resolved->shape, ...$annotations])
                : ['allOf' => [$resolved, $assertions], ...$resolved->shape, ...$annotations];
        }
        if ($assertions === []) {
            return [...$resolved, ...$annotations];
        }

        return [
            'allOf' => [$resolved, $assertions],
            ...array_intersect_key($resolved, array_flip([...self::SCHEMA_ANNOTATIONS, ...self::SCHEMA_DECODING_KEYWORDS])),
            ...$annotations,
        ];
    }

    /**
     * Whether a member holds data rather than document structure, and so is
     * left exactly as the author wrote it.
     *
     * A specification extension is included wherever it appears: no
     * specification gives `$ref` a meaning inside one, and reading a vendor's
     * payload as a reference refused documents that merely showed one.
     */
    private function isData(int|string $key, bool $inSchema): bool
    {
        if (!is_string($key)) {
            return false;
        }
        if (str_starts_with($key, 'x-')) {
            return true;
        }

        if (!$inSchema && $key === self::EXAMPLE_DATA_KEYWORD && $this->dialect === SchemaDialect::OpenApi32) {
            return true;
        }

        return in_array($key, $inSchema ? self::SCHEMA_DATA_KEYWORDS : self::DATA_KEYWORDS, strict: true);
    }

    /**
     * @return array{string, string, string} target file, fragment, reference
     */
    private function target(mixed $reference, string $file): array
    {
        if (!is_string($reference)) {
            throw UnsupportedReference::forValue($reference);
        }
        if (str_starts_with($reference, '#')) {
            return [$file, $reference, $reference];
        }
        $position = strpos($reference, '#');
        $filePart = $position === false ? $reference : substr($reference, 0, $position);
        $fragment = $position === false ? '#' : substr($reference, $position);
        /** @var mixed $self */
        $self = $this->dialect === SchemaDialect::OpenApi32 ? $this->documentOf($file)['$self'] ?? null : null;
        if (is_string($self) && $filePart === $self && preg_match(self::ABSOLUTE_URI, $self) === 1) {
            return [$file, $fragment, $reference];
        }
        if (!$this->graph instanceof DocumentGraph) {
            throw UnsupportedReference::forValue($reference);
        }
        if ($self !== null) {
            // `$self` is the base of the reference, not the file's location:
            // read against the location, it can name another file without
            // anybody noticing.
            throw new InvalidContract(sprintf('$ref "%s" in %s is relative to its $self, and references to other files from a document with $self are not supported', $reference, $this->label($file)));
        }

        return [$this->graph->resolveTarget($file, $filePart, $reference), $fragment, $reference];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function lookup(string $file, string $fragment, string $reference, string $sourceFile): array
    {
        if ($fragment === '#') {
            return $this->documentOf($file);
        }
        if (!str_starts_with($fragment, '#/')) {
            throw UnsupportedReference::forValue($reference);
        }

        $node = $this->documentOf($file);
        foreach (explode('/', substr($fragment, 2)) as $segment) {
            $segment = $this->decodeSegment($segment, $reference);
            if (!array_key_exists($segment, $node) && str_contains($segment, '%')) {
                // RFC 6901, section 6: a pointer in a URI fragment is
                // percent-encoded (`{id}` is `%7Bid%7D`). The raw spelling is
                // tried first, for documents that name a key with a bare `%`.
                $segment = rawurldecode($segment);
            }
            if (!array_key_exists($segment, $node)) {
                throw new InvalidContract(sprintf('Unresolvable $ref "%s" in %s', $reference, $this->label($sourceFile)));
            }
            if (!is_array($node[$segment])) {
                throw new InvalidContract(sprintf('$ref "%s" in %s must point to an object', $reference, $this->label($sourceFile)));
            }

            $node = $node[$segment];
        }

        return $node;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function documentOf(string $file): array
    {
        if ($this->graph instanceof DocumentGraph && $file !== '') {
            return $this->graph->document($file);
        }

        return $this->document;
    }

    private function label(string $sourceFile): string
    {
        if ($this->graph instanceof DocumentGraph && $sourceFile !== '') {
            return sprintf('OpenAPI document "%s"', $this->graph->displayPath($sourceFile));
        }

        return 'OpenAPI document';
    }

    private function decodeSegment(string $segment, string $reference): string
    {
        if (preg_match('/~(?:[^01]|$)/', $segment) === 1) {
            throw new InvalidContract(sprintf('Invalid JSON Pointer escape in $ref "%s"', $reference));
        }

        return str_replace(['~1', '~0'], ['/', '~'], $segment);
    }
}
