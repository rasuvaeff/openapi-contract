# AGENTS.md — openapi-contract

Guidance for AI agents working on this package. Read before changing code.

## What this is

A framework-neutral OpenAPI contract validator for complete PSR-7 exchanges,
in namespace `Rasuvaeff\OpenApiContract`, published as
`rasuvaeff/openapi-contract`. What a release may change is the README's
"Compatibility policy": keep a change within it, or it is a major one. The feasibility phase is closed — the
backend decision and the executable corpus status are recorded in
[FEASIBILITY.md](FEASIBILITY.md). The public API (`Contract`, `Limits`, `Operation`,
`MatchedOperation`, `ValidationResult`, `Violation`,
`ValidationResultFormatter`) is documented in README EN/RU and `llms.txt`;
milestone types stay under `Internal\` and carry `@internal` — never let one
appear in a public signature.

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `composer build`.
2. **No suppressions.** No `@psalm-suppress`, no baseline. Fix the root cause.
3. **Unsupported contract semantics fail closed.** Never ignore an assertion
   keyword, dialect, reference kind, or serialization style merely because a
   backend accepts the rest of the document.
4. **Preserve the public contract.** Update README EN/RU, llms.txt, examples,
   and tests with any API change.
- **CI steps live in [`rasuvaeff/ci`](https://github.com/rasuvaeff/ci).** The
  workflows here keep the jobs, their names and the PHP matrix, and call
  `rasuvaeff/ci/<action>@v1`. Fix a step there, not here. Job names are
  required checks and `release.yml` looks them up: do not rename them. Any
  other `uses:` must reference a 40-char commit SHA with a `# vN` comment.
  Verify with `zizmor --persona=auditor .github/`.

## Commands

No PHP or Composer on the host. Run through Docker:

```bash
make install
make cs-fix
make build
make rector
make mutation
make release-check
```

## Invariants & gotchas

- OAS 3.0 Schema Objects are not Draft 2020-12 schemas. Keep the 3.0
  normalization path separate from the native 3.1/3.2 path.
- What OAS 3.2 added is read under `SchemaDialect::OpenApi32` only; a 3.0 or
  3.1 document with the same fields keeps its verdicts. The methods of a Path
  Item come from `PathItemOperations` alone: a second list of them somewhere
  is how an operation goes unchecked. A 3.2 field that is not evaluated yet
  (nested encoding, `itemSchema` under a type that is no sequence) is refused
  at load in `SequentialMedia`, which also decides whether a body is a list;
  `SequentialBodyDecoder` and `MultipartBodyDecoder::decodeList()` read it.
- Unknown `jsonSchemaDialect` and `$schema` values are errors, not annotations.
- `fromFile()` resolves multi-file documents: relative `$ref`s to sibling
  JSON/YAML files inside the entry file's directory tree, with traversal,
  scheme, and symlink escapes rejected. `fromArray()`/`fromJson()` have no
  trusted filesystem root and accept same-document references only.
- Response selection is exact status, then uppercase range (`2XX`), then
  `default`; do not emit body/header errors if no Response Object matched.
- Validation backends are implementation details. Public diagnostics and
  operation models must not expose backend-specific classes.
- `multipleOf` is not the backend's: `Internal\Schema\Backend\Parser` compiles
  every schema to a Draft 2020-12 whose `multipleOf` parser is
  `DecimalMultipleOfKeywordParser`, judging on the shortest round-trip
  decimals (`DecimalMultiple::holds()`) rather than on the parsed doubles.
  The backend's own keyword answered differently with and without
  `ext-bcmath` (#151); a keyword parsed twice is judged twice, so the parser
  is replaced in the draft, never appended beside it.
- `DocumentCompiler` reads the document and its paths and webhooks; the parts
  are `ServerCompiler`, `SecurityRequirementCompiler`, `ParameterCompiler`,
  `MessageCompiler` (request body and responses) and `OperationCompiler`.
  They share one `SchemaShape`, which remembers the definitions it has
  checked: a second instance checks every definition of a large document again.
- Diagnostics are bounded and redacted. Credentials never belong in rendered
  expected/actual values.
- Use `property-testing-testo` for algebraic laws, round-trips, generation
  postconditions, and corpus replay. Transport, factory, and credential
  interaction contracts belong in `property-testing-openapi`, where public
  adapters use `understudy-testo`. Backend compatibility fixtures use real
  backend objects.
- Code uses `declare(strict_types=1)`, internal types carry
  `@internal`, and public types carry `@api`.
- `tests/fixtures/generated-corpus/requests.json` is **generated, never
  hand-edited**. `rasuvaeff/property-testing-openapi` depends on this package,
  so it cannot be a dev dependency here; the corpus is how its generated
  traffic reaches this suite at all. It records that generator's intent — this
  case was built valid, this one was built to break `enum` in the query — not
  our verdict, because a corpus of our own verdicts pins today's bugs as
  expected behaviour. Re-record with `bin/record-openapi-corpus` from the
  monorepo root when the generator's zoo grows, and `--check` on the same
  command says whether you need to without rewriting anything. A case whose
  verdict moved is a question about this package, and re-recording answers it
  by deleting it — read the case first.
- `tests/fixtures/json-schema-test-suite/` is a verbatim copy of the official
  suite, and `known-divergences.json` next to it lists every case we answer
  differently. A changed verdict is red either way: remove the entry of a fixed
  case, and do not add one without knowing why the verdict moved.
- `tests/Differential/` runs in the **Unit** suite on purpose. The suite
  convention puts non-unit tests under `tests/Integration/`, but those are the
  ones that need a server and are skipped by env; the league and cebe
  differentials are hermetic — they need nothing but dev dependencies, and
  they are the only thing that catches this package agreeing with itself while
  disagreeing with every other reader of the same document. Moving them out of
  the default suite would take them out of CI.
- **`Operation` is an output type with a public constructor.** Nothing
  public validates a hand-built operation: the shapes the constructor takes
  are the compiler's output rather than a checked input, and the validators'
  defensive branches exist because a hand-built one can still reach them. The
  constructor is `@api` all the same — consumers build operations by hand in
  their tests, so it was frozen in practice — and it is append-only: a minor
  may add a defaulted parameter at the end, never reorder or remove one, and
  callers use named arguments. `CompiledParameter`, `CompiledRequestBody`
  and `CompiledResponses` are read shapes whose variance is declared:
  consumers read them, minors may add keys to them. The two body shapes
  promise exactly what `MessageCompiler::assertContent()`/`assertHeaders()`
  check — widen the shape when you widen the check, not before.
- **Every document schema is compiled at load time.** `Contract::__construct`
  walks `OperationSchemas::of()` and compiles each schema in the direction
  the validators will read it in, and `SchemaValidator::compiledSchema()`
  parses every backend node eagerly (`assertParsed()`), because the backend
  otherwise parses a nested member on the first value that reaches it and
  wraps a parse error into a schema that throws when validated. Add a new
  position the validators read a schema at → add it to `OperationSchemas`,
  or the load-time guarantee in README silently stops covering it.
- **Definitions are shared, verdicts are not.** `SchemaValidator::sharedSchema()`
  compiles each `$defs` member once per dialect and direction. It must give up
  — and let the schema be compiled whole, on its own — whenever a name could
  mean something else: a different body under a registered name, a reference to
  a definition the schema does not carry, a reference that is not
  `#/$defs/<name>`. Definitions are registered only after every new one has
  parsed. `$ref` strings are never rewritten: `discriminate()` and the
  `expected` of a violation read them.
- **A deferred reference may not sit where the wire decoders read maps.**
  The resolver defers a shared component to `$defs` only at
  `SHARED_DEFER_DEPTH` (three array levels below the Schema Object root) or
  deeper, and a deferred node carries only `type` (with its
  `nullable`) and `format`. The form and
  multipart decoders and the parameter codec read `properties`/`items` maps
  off the root and its direct members — depths 1 and 2 — so widening what
  they read, or moving the deferral horizon up, has to happen in the same
  change as teaching `DeferredReference` to carry what they need.
- **A `$ref` branch of a discriminated union is always deferred.** The
  resolver keeps the referenced branches of a `oneOf`/`anyOf` that sits
  beside a `discriminator` as local `{$ref: '#/$defs/…'}` nodes whatever
  their depth, because `SchemaValidator::discriminate()` matches the
  discriminator value against the def's name (the component's JSON
  Pointer) to report one branch's leaves — an inlined branch has no name
  left to match. No wire decoder reads a `oneOf`/`anyOf` member, so the
  decoder-horizon rule above is not crossed; if one ever does, it has to
  follow the reference.
- **`deepObject` is the exception to both rules above, because it follows
  references.** `DeepObjectDecoder` reads brackets into a tree the way PHP
  does and types the leaves through `SchemaBranches`, which looks a member up
  through `$ref` (in the `$defs` of the *root* schema: the form body's, not
  the property's), `allOf`, `anyOf` and `oneOf` at any depth. `SchemaBranches`
  answers which types to try, never whether a value is valid: a branch that
  says nothing is skipped, and the backend judges the decoded value. Leaves of
  alternatives are typed together, so branches that differ only in a member's
  type (`{a: string}` against `{a: integer}`) read `5` as the integer.
- **Body schema violations are one per leaf, bounded.**
  `SchemaValidator::failures()` flattens the backend's error tree to
  `SchemaFailure` leaves (path, keyword, the one assertion as `expected`),
  expands `required` to one leaf per missing member, dedupes by path and
  keyword, and cuts at `MAX_FAILURES` (= the backend's `max_errors`).
  `MessageReading::bodySchemaViolations()` turns them into violations for
  both sides. The codes are the contract; counts, paths and wording are
  diagnostics — but README EN/RU and llms.txt state them, so change all
  three together.
- **The directional rewrite drops `required` entries, not properties.**
  `SchemaValidator::effectiveSchema()` — exported as
  `SchemaCheck::effective()` — keeps a `readOnly`/`writeOnly` property
  declared and typed and removes only its `required` entry for the foreign
  direction. `property-testing-openapi` builds values against this rewrite;
  changing what it does is a verdict change for the generator too.
- **A budget is a policy, not a verdict.** `Limits` carries them and every
  factory takes one. `*.body.too_large` says the validator declined to read a
  body; it must never be reworded into a claim that the message is wrong, and
  a third `ValidationResult` state is deliberately not the answer — it would
  change what `isValid() === false` means for every existing consumer.
- `examples/` is part of the public contract; every listed script must run.
- CI actions stay SHA-pinned with read-only permissions and checkout
  credentials disabled.

## Mutation gate: known equivalent classes

**`composer mutation` runs `infection --with-uncovered`.** Infection is fed by
testo's codecov map, which is built from `#[Covers]`, so a class that no test
names is not "covered by whatever executes it": its mutants are `Not Covered`
and count against the score. Without the flag they would not exist at all (the
body decoders, the value decoder, the message-reading trait and the response
selection object were in that position until the 1.0 preparation wave, and
adding them moved the mutant count by roughly 470). Add the `#[Covers]` when you
add a class and check the mutant total after. The differential and corpus tests
stay `#[CoversNothing]` on purpose: naming the classes there bought about five
kills and made the heavy replay run once per mutant.

State at the `--with-uncovered` rollout: 3387 mutants, about 95% overall MSI
with assertions off (CI conditions), 33 Not Covered, about 140 Escaped, 4 Timed
Out (real infinite loops: the `$offset` and `$index` mutants, the empty-chunk
loop in `MessageReading`). What is left falls into the classes below; a new
survivor outside them is a test to write, not a class to add.

- Dead guards, reachable only by a hand-built value or never: the
  `\LogicException` shape checks (`DocumentCompiler`, `ParameterCompiler` and `ServerCompiler` regex
  failures, `ResponseSelector` empty key, `JsonPointerResolver` deferred
  reference), the unreachable arms of `SchemaValidator::isSpuriousAdditionalProperties()`
  (`args()['properties']` is always a list, the error's schema is always the
  closed object) and `assertion()` (the keyword is always in its own schema),
  the `DeepObject` match arm of `ParameterCodec::serialize()`, the default arm
  of `ParameterCompiler::assertSupportedStyle()`, "YAML loading requires
  symfony/yaml" (a dev dependency) and the unreadable-after-`is_file()` branch of
  `DocumentGraph` (needs a file that vanishes between two calls; `chmod` does
  nothing to root and means nothing on Windows).
- Arithmetic that cannot change a verdict: `DecimalMultiple` works on digit
  strings, so `(int)` casts of numeric strings, the sign (`ltrim` of `-`,
  `$remainder * 10 - $digit` is the negated value), the leading zeros, the
  `JSON_PRESERVE_ZERO_FRACTION` flag and the early `return` for a zero value are
  all absorbed by the later steps; `DecimalMultipleOfKeyword` is only called
  with numbers, and its error arguments are diagnostics the package does not
  expose. The `is_nan`/`is_finite` guard of the keyword parser is dead: a
  schema reaches it through `json_encode`, which refuses both.
- Backend options that gate keywords with nothing registered behind them
  (`allowGlobals`, `allowKeywordValidators`, `allowMappers`, `allowPragmas`,
  `allowTemplates`, `decodeJsonString`). `allowDataKeyword`, `allowFilters` and
  `allowSlots` are NOT in this class: each changes whether a malformed value
  refuses, and `SchemaBackendTest` pins that.
- Keys and caches: the concatenations that build `SchemaValidator`'s dedupe and
  compilation keys are injective whatever their order (keyword names and the
  two enum names cannot be suffixes of one another), and the cache `return` is
  an optimization.
- The rest of the classes in the paragraph below (`MediaType` and
  `explode()` limits, `array_pad` over inputs that always split in two,
  `MessageReading` chunk arithmetic, route bucketing, `array_values()` over
  decoded lists, the DocumentGraph filesize pre-check).

`composer mutation` (minMsi 92) leaves a stable set of escaped mutants that
are equivalent by analysis — do not chase them, and re-classify anything new:
injective key/template concatenations (a reordered or trimmed key that stays
injective changes nothing observable), unreachable defensive guards kept for
psalm typing — including the shape checks in `ResponseValidator`'s header loop,
which the compiler now rejects at load time and which only a hand-built
`Operation` can still reach — `explode()` limit bumps where only `[0]` is read,
`array_pad` on inputs that always split into two parts, throw-order swaps that surface
the identical message from a later check, opis parser options that gate
keywords the schema compiler already rejects fail-closed, the DocumentGraph
filesize pre-check whose removal falls through to the identical post-read
byte-budget throw, the scheme-detection regex anchor whose removal only
widens an already fail-closed rejection (a colon in a later path segment),
and the canonical-delimiter index in `ParameterCodec::parseDelimitedQuery()`
(every wire form of a delimiter is folded to the chosen one before the
split, so any element of the list produces the same partition), the
`array_values()` calls over a Path Item's and an Operation's `parameters`
in `ParameterCompiler::compile()` (a JSON array decodes to a list, so
the re-index has nothing to change and only the pointer index would move),
and — since the message-reading trait joined the coverage map — the whole
chunking arithmetic of `MessageReading::bodyContents()`: a larger `$remaining`
or a wider `read()` window still lands on the same `> $maxBytes` check, and
`break` against `continue` on an at-eof empty chunk differ only in re-testing
the `while` condition that is already false. Route bucketing escapes in the
widening direction only: the always-scanned bucket is a superset, so a mutant
that puts more routes into it loses the optimization and not a verdict — a
mutant that narrowed bucketing would change selection, and those are killed.
The keyword test on the
single-subschema branch of `SchemaValidator::effectiveSchema()` (`items` or
`additionalProperties`) escapes under negation because `properties` is
consumed by the branch above it and every other keyword the loop visits is a
list, so the widened condition never reaches a node it would rewrite
differently. The two `return [];`
guards in `OperationSchemas` that answer a non-array `content` or `headers`
escape under removal because the `foreach` they protect then iterates a
non-array — a PHP warning and the same empty result — and the walk's
`(string) $name` casts, like the decoder's, only spell a numeric key PHP
normalises back. The media-type selection helpers
in the same trait escape for the reasons above: the rank sentinel is below
every specificity, the key/definition type guard is reachable only through a
hand-built `Operation`, and the strict `>` is untestable because no two
declarations of equal specificity can match one media type. In the
resolver, the shared-component branch escapes in three shapes: the
`!array_key_exists` guards around a def registration flip to `||` without
changing anything (a def name belongs to one target, whose resolution is
deterministic, so overwriting rewrites the same value), the plain
`return $this->merge(...)` of a protected reuse removes into the identical
Reference-Object reuse branch below it, and unwrapping the
`array_map($this->materialize(...))` over the carried defs only moves the
materialization into the receiving root's final pass.

## When you finish

Run `composer build`, `composer rector`, and `git diff --check`. Run mutation
when source validation or selection behavior changes.
