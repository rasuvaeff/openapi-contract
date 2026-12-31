# rasuvaeff/openapi-contract

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/openapi-contract/v)](https://packagist.org/packages/rasuvaeff/openapi-contract)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/openapi-contract/downloads)](https://packagist.org/packages/rasuvaeff/openapi-contract)
[![Build](https://github.com/rasuvaeff/openapi-contract/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/openapi-contract/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/openapi-contract/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/openapi-contract/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/openapi-contract/actions/workflows/static-analysis.yml)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)

[Русская версия](README.ru.md)

Framework-neutral validation of PSR-7 request/response exchanges against
OpenAPI 3.0, 3.1 and 3.2 contracts.

> Using an AI coding assistant? [llms.txt](llms.txt) is a compact,
> self-contained API reference for this package.

## Requirements

- PHP 8.3 – 8.6
- `psr/http-message` implementations for the exchanges you validate — bring
  your own (`nyholm/psr7` is suggested for the CLI runner and the examples:
  `composer require nyholm/psr7`)
- `psr/http-server-middleware` (PSR-15) and `psr/http-factory` (PSR-17) for
  `ContractMiddleware`
- `symfony/yaml` only when loading YAML documents (suggested, not required)
- no extension beyond `json`: `multipleOf` is judged on the decimals the
  document and the message spell (`64.1` is a multiple of `0.1`;
  `64.10000000000001` is not), exactly, whether or not `ext-bcmath` is
  loaded — the backend's own arithmetic, which read the parsed doubles and
  answered differently with and without the extension, is not used (#151)

## Installation

```bash
composer require rasuvaeff/openapi-contract
```

## Usage

### Loading a contract

`Contract` is the immutable compiled document:

```php
use Rasuvaeff\OpenApiContract\Contract;

$contract = Contract::fromArray($document);
$contract = Contract::fromJson($json, source: 'openapi.json');
$contract = Contract::fromFile('openapi.yaml'); // needs symfony/yaml
```

Loading fails closed: unsupported OpenAPI versions throw
`UnsupportedVersion`, unknown JSON Schema dialects, remote references,
ambiguous path templates, duplicate operation identities, a document that
declares neither `paths` nor `webhooks` operations, and malformed
document shapes throw `InvalidContract`, and parameter `content`
serialization or unsupported styles throw `UnsupportedSerialization`.
Every Schema Object the validators will read — each parameter's, each
request and response media type's, each response header's and multipart
part header's — is compiled while the contract is built, in the direction
it will be read in, so a schema this package cannot evaluate (an assertion
keyword outside the support matrix such as `contentSchema`, a `$schema`
naming another dialect, an OAS 3.0 `exclusiveMinimum` written as a number,
a `pattern` the backend cannot parse, wherever it is nested) is
`InvalidContract` out of the factory and never out of a `validate*()` call.

Every exception this package raises implements `ContractException`, so a
caller can catch the package as one type: `InvalidContract` (with
`UnsupportedVersion` and `UnsupportedSerialization` under it),
`InvalidLimits`, `UnknownOperation` and `ContractViolation`. The concrete
base classes stay what they were — `\InvalidArgumentException` and
`\RuntimeException` — so existing catches keep working.

A header parameter named `Accept`, `Content-Type` or `Authorization` is
ignored, as the specification requires: HTTP gives those three a meaning of
their own, and OpenAPI describes them elsewhere — content negotiation by the
`content` map, authentication by the security schemes. Under OAS 3.0 a
`requestBody` on `GET`, `HEAD` or `DELETE` is ignored too, which is what that
dialect tells consumers to do; from OAS 3.1 on it is permitted and validated.

Every path-template placeholder must have an effective `in: path` parameter
with the same name and explicit `required: true`; extra path parameters are
rejected while compiling the contract.

Declarations are read strictly rather than leniently. A `requestBody`,
`parameters`, `content`, `encoding`, `headers` or Schema Object whose shape
this package cannot read is `InvalidContract` at load time, not a silently
unchecked part of the contract — and the check reaches every subschema, so an
unreadable `items` or `properties` member is refused where it is written rather
than on the first message that reads it; a boolean field written as a string
(`required: "true"`) is rejected instead of falling back to its default; a
schema carrying a value JSON cannot encode (YAML's `.nan` and `.inf`) is
rejected before it can reach the validation backend; a document whose `paths`
produce no operation at all is rejected rather than compiled into a contract
that answers `UnknownOperation` to every request; and a YAML file that does
not parse is reported as `InvalidContract`, never as the parser's own
exception type.

`$ref` siblings are read by the dialect the document declares. In 3.0 they are
ignored everywhere — the specification says a Reference Object's added
properties "SHALL be ignored", and a 3.0 Schema Object holds a Reference
Object rather than a 2020-12 schema. From 3.1 on a Reference Object keeps only
`summary` and `description`, which override the referenced ones, while a
Schema Object's siblings apply *in addition* to what the reference brings, as
2020-12 requires: `{$ref: Count, maximum: 10}` asserts both `Count` and the
maximum, and compiles to the corresponding `allOf`.

`fromFile()` also resolves relative `$ref`s to sibling JSON/YAML files.
Every referenced file must stay inside the entry file's directory tree:
absolute paths, URI schemes, percent-encoded paths, traversal, and symlink
escapes are rejected before any read, and resolution errors report paths
relative to the document root. `fromArray()` and `fromJson()` have no
trusted filesystem root and accept same-document references only.

Pass `only:` to any factory to compile just the operations you use, by key:

```php
$contract = Contract::fromFile('openapi.yaml', only: ['listTags', 'GET /health']);
```

The document's other path operations and its webhooks are not compiled, so an
unsupported one cannot refuse the document; they do not match a request either.
A key the document does not declare throws `UnknownOperation`. Root servers and
security schemes are always compiled. Use it for a client of a few operations,
not for a middleware: a request to an unselected concrete path may match a
selected templated one.

`Operation` also carries the annotations `summary`, `description`, `tags`,
`deprecated` and `extensions` (the `x-*` fields of the operation itself, as
written; those of its Path Item are not among them), and a parameter its
`description` and `deprecated`; validation never reads them.

Documents are bounded: byte size, JSON depth, `$ref` depth, the number of
nodes a document expands into, a reference-resolution budget, and — for
multi-file documents — file-count, byte and node budgets shared across the
whole reference graph. The node budget is the one that bounds YAML: anchors
and aliases produce nodes out of no bytes at all, so a file well inside the
byte budget can still expand into hundreds of millions of nodes. The
resolution budget (`resolvedNodes`) bounds the work of inlining: a component
shared by many operations is visited once per use, so a large description
costs more resolution than it has nodes — GitHub's REST API, at 1 239
operations, needs about 360 000 of the default million.

#### Budgets

`Limits` carries the budgets that are the caller's to set, and every factory
takes one:

```php
use Rasuvaeff\OpenApiContract\Limits;

$contract = Contract::fromFile('openapi.yaml', new Limits(
    documentBytes: 40 * 1024 * 1024,   // default 10 MiB
    messageBodyBytes: 8 * 1024 * 1024, // default 1 MiB
    documentFiles: 256,                // default 64
    documentNodes: 20_000_000,         // default 5 000 000
    resolvedNodes: 4_000_000,          // default 1 000 000
));
```

A budget is a policy, not a verdict. A body over `messageBodyBytes` is
reported as `request.body.too_large` / `response.body.too_large`, and that
code says the validator declined to read the body — not that the message was
found wrong. A gate that rejects on `isValid()` would therefore reject traffic
it never judged, so an application whose bodies are legitimately larger raises
the budget instead of reading the violation as a failure. The defaults are
small on purpose: an unbounded read inside a middleware is a denial of
service. A budget below 1 is refused with `InvalidLimits`, an
`\InvalidArgumentException` that implements `ContractException`.

### Operations and matching

```php
foreach ($contract->operations() as $operation) {
    // Operation: key, operationId, method, path, parameters, requestBody,
    // responses, security, servers, dialect, webhook, summary, description,
    // tags, deprecated, extensions
}

$matched = $contract->match($request);        // MatchedOperation|null
$matched = $contract->requireMatch($request); // throws UnknownOperation
$operation = $contract->operation('pets.get'); // throws UnknownOperation

// The Response Object a status resolves to — exact code, then the NXX range,
// then `default` — as response validation selects it; null when the status is
// not declared, or is not an HTTP status at all.
$declared = $operation->responseFor(404); // ['key' => '4XX', 'definition' => [...]] | null
```

`Operation` identity is the `operationId` when present, otherwise the stable
`METHOD /path` fallback. `Operation` is a read model: a contract is built by
compiling a document, and the shapes the constructor takes are the compiler's
output rather than a checked input — nothing public validates a hand-built
operation. The constructor is public API all the same, because consumers
build operations by hand in their tests: it is append-only (a minor release
may add a defaulted parameter at the end, never reorder or remove one), so
construct it with named arguments. The shapes a consumer imports —
`CompiledParameter`, and `CompiledRequestBody`/`CompiledResponses` for
`$requestBody`/`$responses` — are read-only for it, and a minor release may
add keys to them. `CompiledRequestBody` and `CompiledResponses` are the
Request Body Object and the Responses Object as the compiler leaves them:
every `$ref` on the way to a schema resolved, `required` a boolean,
`content` keyed by media type, `encoding` and `headers` keyed by property and
header name, and every `schema` a boolean or a keyword map (the empty map
being the unconstrained schema); what the document wrote beside those keys
is kept as written. A schema that refers to itself — a tree whose
`children` are trees, a thread, a nested error — cannot be inlined, so the
members of every reference cycle are kept as the schema's `$defs`, named
after their JSON Pointer (`#/components/schemas/Node` becomes
`components.schemas.Node`, a member of another file `a.json:Node`), and the
reference back to one is a local `{$ref: '#/$defs/…'}` carrying the
target's `type` (with `nullable` in OAS 3.0) and `format`; the schema the cycle starts from is inlined
where it is first met and kept as a def as well. A `$ref` branch of a
`oneOf`/`anyOf` that declares a `discriminator` is kept as the same local
`$ref`, whatever its depth, so the branch keeps the component's name for
the diagnostics to match the discriminator value against; a branch written
inline stays inline. A schema without a cycle, a shared component or a
discriminated union has no `$defs`. A reference cycle outside a schema — a Path Item or a
Response that reaches itself — is refused, as is a cycle with no schema in
it.

A component reached again anywhere in the document — the shared-component
DAG a large `components` section is — is likewise never resolved twice: the
first resolution is kept for the whole document, and every further use at
least one level below the members the wire decoders read (`properties`
values, `items`, `additionalProperties` of the schema and of its direct
properties) becomes the same local `{$ref: '#/$defs/…'}`, with the
definitions it reaches riding along so the references resolve. Uses the
decoders read maps off stay inlined, because a deferred node carries only
`type`, `nullable` and `format`. Stripe's published `spec3.json` (8 MB, OAS 3.0, a
handful of large schemas reached from hundreds of others) loads this way
with the default limits: a definition is compiled once for all the schemas
that carry it, and the 612 operations take about 9 seconds and 350 MiB
(PHP 8.5, one core).
 `CompiledResponses` is keyed by status code as PHP reads
it (`"200"` is `int 200`), by the `NXX` range, or by `default`. Compiled parameters carry `allowReserved` for those consumers:
validation never reads it, because a value that leaves a reserved character
unencoded cannot be told from the delimiter it looks like — the package reads
such a query exactly as the SAPI does — while a consumer that renders a query
value cannot derive it from the schema and needs it to decide whether reserved
characters are percent-encoded. A Path Item's parameters and an Operation's are
merged by location and name, and an Operation's declaration replaces the Path
Item's for the same pair, as the specification requires; the same pair
declared twice *within* one list is rejected, because a parameter is unique by
name and location and reading either declaration would silently drop the
other. Header names compare case-insensitively, so `X-Trace` and `x-trace` are
one parameter. Compiled parameters keep declared `example`/
`examples` values as annotations: validation ignores them, while the generator
package feeds them into its deterministic example phase. An Example Object
reached through `$ref` is resolved; what an example *contains* is data and is
kept exactly as written, `$ref`-looking members included — as are a Schema
Object's `default`/`const`/`enum` and every specification extension. `MatchedOperation` carries the operation and the raw path parameters
extracted from the URI. Matching honours server base paths,
prefers concrete paths over templated ones, and splits the path on the raw
`/` before decoding each segment exactly once — so a percent-encoded
separator is part of its segment, never a boundary: `/pets/a%2Fb` matches
`/pets/{name}` with `name` decoded to `a/b`, the value the application
receives, and `/a%2Fb/x` does not match `/a/b/x`. A trailing slash is part of the path: `/pets` and `/pets/` are different
resources, as RFC 3986 has them. A
placeholder may share its segment with literals (`/report.{format}`,
`/v{version}/items`, `/{a}-{b}`); the literal runs are matched as written.

#### Webhooks

The `webhooks` map of OpenAPI 3.1 and later is compiled too, one `Operation` per method
each entry declares, and a delivery is validated by the name the receiver
knows it under:

```php
$result = $contract->validateWebhook('payment.completed', $request);
$result = $contract->validateWebhook('payment.completed', $request, $response); // the exchange

foreach ($contract->webhooks() as $name => $operations) {
    // 'payment.completed' => [Operation, ...], in document order
}
```

A webhook is a Path Item without a path: no template, no path parameters
(`in: path` is refused as `InvalidContract`), no server matching — the
delivery's URL is the receiver's own, and nothing in it names the webhook,
so `match()` never returns one and `operations()` lists path operations
only. Everything else is the ordinary request pipeline: `parameters` in
the query, header and cookie, `requestBody` by media type, and `responses`
for what the receiver answered, judged when a response is passed alongside
the request. A webhook operation's identity is its `operationId` when
present, otherwise `WEBHOOK <METHOD> <name>`; it is reachable through
`operation()` and `validateResponse()` by that key, carries the map key in
`Operation::$webhook` (`null` for a path operation), and its violations
point under `/webhooks/<name>` in the document. A delivery for a name the
document does not declare, or a method the entry does not, is a single
`request.operation.unknown` violation, as an unmatched request is. From
3.1 on a document may declare only `webhooks`; one that declares neither `paths`
nor `webhooks` operations is refused, and so is a 3.0 document carrying a
`webhooks` member, which that version does not have.

Servers are compiled as a full model (`Operation::$servers`): scheme, host,
port, and base path, with operation > path > root precedence and server
variables substituted with their declared defaults. An absolute server
constrains every URI component the request actually carries — normalized
scheme, host, and effective port (`443` for `https`, `80` for `http`) — so
the same path on two hosts selects only the right operation; a relative
server and a path-only request URI stay host-agnostic — a request that carries
no authority is matched by path alone, and is deliberately not rejected for
failing to name a host it never claimed. Undeclared variables,
missing or non-enum defaults, unsupported schemes, and userinfo/query/
fragment parts of a server URL fail closed at compile time.
When the request path is declared but no server authority agrees,
validation reports `request.server.mismatch` instead of
`request.operation.unknown`.

Parameters are deserialized where an encoding exists and read as sent where
one does not. A path segment and a query string are built out of RFC 3986
delimiters, so a value carrying one has to be escaped and RFC 6570 says how:
both are percent-decoded, and a query is form-encoded content, so `+` is a
space. A cookie is decoded too, because every SAPI decodes `$_COOKIE`; its
pairs are split on `;` (with the optional whitespace RFC 6265 allows after
it) and never on `&`, which is an ordinary cookie-octet — `sid=abc&def` is
one cookie with a seven-character value. A wire string is read as an
`integer` or `number` only when it spells one by the JSON number grammar
(`-?(0|[1-9][0-9]*)(.[0-9]+)?([eE][+-]?[0-9]+)?`, nothing before or after):
`.5`, `5.`, ` 5`, `5\n` and `0x1A` stay strings and fail the schema, and an
integer past PHP's range keeps its magnitude as a float rather than
saturating. A
**header field value is read verbatim** — HTTP treats it as opaque octets,
nothing in the wild escapes one, and decoding it would rewrite a value the
application receives intact (`X-Path: /a%20b` is a literal path; `X-Discount:
50%` is not a broken escape). The price is explicit: a header value cannot
carry its own style delimiter, because there is no escape left for it.

`style: deepObject` is read the way PHP reads brackets, and so further than
OpenAPI defines it. The specification covers an object of scalars; documents
use the style for lists, nested objects and unions too:

| On the wire | Value |
|---|---|
| `f[a]=1&f[b][c]=2` | `{"a": 1, "b": {"c": 2}}` |
| `f[]=x&f[]=y`, `f[0]=x&f[1]=y` | `["x", "y"]`; indices with a gap are the members of an object, as is any index where the schema admits an object and no list |
| `f=5` | the value itself, for a union such as a number or a range |

Each leaf takes the type of its own schema, found through `$ref`, `allOf`,
`anyOf` and `oneOf`. Where alternatives give one leaf several types, the
narrower reading wins, as it does for `type: [string, integer]`: `5` is an
integer. A leaf given twice is `request.parameter.duplicate`; a name that is
both a value and a container, malformed brackets and more than 64 levels are
`request.parameter.serialization`.

#### Types of a value on the wire

Text is typed by the `type` of its schema. A schema without one is read through
its `$ref`, `allOf`, `anyOf` and `oneOf`, so `?limit=5` is an integer under
`anyOf: [{type: integer}, {type: "null"}]`. This holds for parameters, response
and part headers, form properties and text parts, and for the items and members
inside them.

- Alternatives that are all lists (or `null`) make the value a list. Where a
  single value is admitted beside a list, or the schema is a composed object,
  the text is read as a single value; declare the `type` to have it read
  otherwise. So `?v=a,1` is not an object under `anyOf: [{type: object, …},
  {type: "null"}]`, and is one under `type: [object, "null"]`. A `deepObject`
  parameter is read as an object either way.
- The narrower reading wins, as above: text that reads as a number is never
  tried as a string too, so a string alternative for digits only does not
  accept them beside a stricter number.

### Security schemes

```php
foreach ($contract->securitySchemes() as $name => $scheme) {
    // $scheme['type']: apiKey | http | mutualTLS | oauth2 | openIdConnect
    // apiKey: name, in — http: scheme, bearerFormat? — oauth2: flows —
    // openIdConnect: openIdConnectUrl
}
```

`components.securitySchemes` is compiled into an immutable typed map keyed by
the names that `Operation::$security` requirements refer to, so a consumer
never re-reads the raw document to learn that `apiKey` lives in the
`X-Api-Key` header. Each scheme carries `type` plus exactly the fields its
type defines: `apiKey` — `name`, `in` (`query`/`header`/`cookie`); `http` —
`scheme`, optional `bearerFormat`; `oauth2` — `flows` with the declared
`implicit`/`password`/`clientCredentials`/`authorizationCode` flows (and
`deviceAuthorization` in 3.2), each
with its URLs and `scopes`; `openIdConnect` — `openIdConnectUrl`;
`mutualTLS` (not in OpenAPI 3.0) — nothing else. Descriptions and extensions
are dropped. A scheme without a supported `type`, or missing a field its type
requires, fails closed as `InvalidContract` at compile time. Two things are
checked for shape only: an `oauth2` scheme whose `flows` object declares no
flow compiles to an empty `flows`, and the URL fields (`tokenUrl`,
`authorizationUrl`, `refreshUrl`, `openIdConnectUrl`) must be non-empty
strings but are not parsed as URLs.

### OpenAPI 3.2

A `3.2.x` document compiles with the rules of 3.1 plus what the version
added. Everything below applies to 3.2 documents only: under 3.0 and 3.1 the
same fields are unknown to the specification and are read past, as before.

```php
$contract = Contract::fromArray([
    'openapi' => '3.2.0',
    'info' => ['title' => 'Search', 'version' => '1'],
    'paths' => ['/orders' => [
        'get' => [
            'parameters' => [[
                'name' => 'filter',
                'in' => 'querystring',
                'content' => ['application/x-www-form-urlencoded' => ['schema' => [
                    'type' => 'object',
                    'properties' => ['page' => ['type' => 'integer']],
                    'additionalProperties' => false,
                ]]],
            ]],
            'responses' => ['200' => ['description' => 'ok']],
        ],
        'additionalOperations' => ['LINK' => ['responses' => ['204' => ['description' => 'linked']]]],
    ]],
]);

$contract->validateRequest(new ServerRequest('GET', '/orders?page=2'))->isValid(); // true
$contract->operation('LINK /orders')->method;                                      // 'LINK'
```

| Feature | How it is read |
|---|---|
| `query` | an operation like any other, key `QUERY /path` |
| `additionalOperations` | one operation per key, webhooks included. The method is matched in the case it is written in (`LINK` is not `link`); a method that has a field of its own is refused there |
| `in: querystring` | the whole query string as one value of the one media type its `content` declares: a form (`+` is a space), a JSON type, or any other type with a string schema or none (percent-decoded, `+` stays `+`). An empty query counts as absent. It excludes `in: query` parameters and a second `in: querystring` |
| `style: cookie` | the name and the value are taken as they travel, without percent-decoding; `style: form` still decodes. `explode: false` with an array or an object is refused |
| `deviceAuthorization` | an OAuth flow with `deviceAuthorizationUrl` and `tokenUrl` |
| `discriminator.defaultMapping` | names the branch to report on when the value is absent or names none; as with the rest of `discriminator`, never the verdict |
| `components.mediaTypes` | a `$ref` to a Media Type Object under `content` is resolved |
| `$self` | an absolute `$self` is recognised in a `$ref` that repeats it, which makes it a same-document reference |
| `$schema`, `jsonSchemaDialect` | JSON Schema 2020-12 and the two published 3.2 dialects, `…/oas/3.2/dialect/2025-09-17` and `…/2026-02-26` |

The violations of an `in: querystring` parameter have the location
`querystring` and point at the schema under its `content`. In
`Operation::$parameters` it carries `content`, and `schema` repeats the schema
declared there. Because the whole query is one value, an API key sent in the
query is a part of it: a form schema with `additionalProperties: false` has to
declare the key's name.

A body that is a sequence is read as a list. `schema` judges the whole list,
`itemSchema` every item; the index is part of the instance path (`$[1].id`):

```php
$contract = Contract::fromArray([
    'openapi' => '3.2.0',
    'paths' => ['/events' => ['get' => ['responses' => ['200' => ['content' => [
        'text/event-stream' => ['itemSchema' => [
            'type' => 'object',
            'required' => ['event'],
            'properties' => ['event' => ['enum' => ['created', 'deleted']]],
        ]],
    ]]]]]],
]);
```

| Media type | An item |
|---|---|
| `application/jsonl` | one JSON text per line; a blank line is an error |
| `application/x-ndjson`, `application/ndjson` | the same, blank lines are skipped |
| `application/json-seq`, any `+json-seq` type | one JSON text after each record separator (RFC 7464); a number or a literal without whitespace after it is refused as truncated |
| `text/event-stream` | an object with `data` and, where the event sets them, `event`, `id` and `retry` (an integer). Comments, unknown fields and events without `data` are not items. A last event without its blank line is judged, though a browser would drop it |
| `multipart/*` except `multipart/form-data` | a part, by position, in requests and responses |

A multipart body is read by position when it declares `itemSchema`, or a
`schema` of type `array`, or one without a type but with `items` or
`prefixItems`, or only positional encodings. An object schema keeps reading a
request by part name. A part has the schema `prefixItems` has at its position,
then `items`, then `itemSchema`, and the encoding `prefixEncoding` has there,
then `itemEncoding`; of an encoding only `contentType` and `headers` apply.
Without a `contentType` any type is accepted. A JSON part is decoded, any other
is the string it is, read as a number or a boolean where the schema asks for one.

A sequence that cannot be read is `request.body.decode` or
`response.body.decode`. An empty response to a sequential media type other than
multipart is a list without items, not `response.body.missing`. A string
`schema` without `itemSchema` still describes the raw text, and without either
the body is not read. The body is always judged as a whole message within
`messageBodyBytes`: a stream that does not end cannot be validated.

A `Set-Cookie` response header with an array or an object schema is read one
header line per value. An array has the lines as they are; an object, which
needs `explode: true`, has the cookies by name with their attributes in the
value (`lang` → `en-US; Path=/`). An object schema without `explode: true`, a
line without `=` and a repeated name are `response.header.serialization`.

Not supported yet, and refused when the document loads:

- `itemSchema` under any other media type or a range (`*/*`), and in the
  `content` of an `in: querystring` parameter;
- `prefixEncoding` and `itemEncoding` of a multipart body read by name
  (`multipart/form-data`, a range, an object schema), `encoding` of one read by
  position, and an `encoding`, `prefixEncoding` or `itemEncoding` nested in an encoding;
- `contentSchema` in any schema, as under 3.1, so the JSON inside the `data` of
  an event can be described as a string only;
- a `$ref` to another file from a document that declares `$self`, and a
  reference to another document by its `$self`;
- a security requirement that names a scheme by URI.

A path template that repeats a parameter name (`/a/{id}/b/{id}`) is refused
too: 3.2 forbids it in so many words. The annotations 3.2 added (`summary` of
a response, `deprecated` and `oauth2MetadataUrl` of a security scheme, `kind`
and `parent` of a tag, `name` of a server) do not affect a verdict; those of a
security scheme are dropped with its other annotations.

### Validating exchanges

```php
use Rasuvaeff\OpenApiContract\ValidationResultFormatter;

$result = $contract->validateRequest($request);
$result = $contract->validateExchange($request, $response);
$result = $contract->validateResponse('pets.get', $response);

$result->assertValid(); // throws ContractViolation when violations exist
$diagnostics = (new ValidationResultFormatter())->format($result);

foreach ($result->violations as $violation) {
    // Violation: code, operation, location, instancePath, specPointer,
    // expected, actual, message, keyword
}
```

`ValidationResult` is an immutable list of `Violation` values with stable
codes (`request.parameter.missing`, `response.body.schema`, ...) and JSON
Pointers into the OpenAPI document. A body that fails its schema is
reported per leaf failure, not once for the whole body: each
`request.body.schema` / `response.body.schema` violation names the failing
member in `instancePath` (`$.age`, `$.children[2].name`, `$['a b']` for a
name that is not an identifier), the assertion it failed in `keyword`
(`minimum`, `type`, `required`, ...; `null` on every other violation), and
carries that one assertion as `expected` — `{"minimum": 0}` rather than
the media type's schema. A `required` member the value lacks is reported
at the path it would have had, with `null` as `actual`. The list is
bounded at twenty leaves in the backend's order, a leaf two branches of a
union report alike is reported once, and a failure of the value itself —
a wrong `type` at the root, a `oneOf` that no branch or two branches of
accept — keeps `instancePath` `$`. The codes are the contract; the number
of violations a body yields and their paths are diagnostics, and a
consumer that asserted exactly one body violation at `$` will now see
more. For a `oneOf`/`anyOf` that declares a `discriminator`, the
diagnostics follow the branch the `propertyName` value names — through
`mapping`, as a `$ref` or a component name, else by the component name the
value spells — instead of reporting every branch's errors; a value that
names no branch is one violation at the discriminator member with the
keyword `discriminator`. The verdict is untouched: every branch is still
evaluated, as [Violation codes](#violation-codes) pins. So that the branch
can be named, a `$ref` branch of a discriminated union is compiled as a
local `{$ref: '#/$defs/…'}` — the form a shared component takes — rather
than inlined; a branch written inline has no name and is never chosen.
Response selection follows exact status,
then the `NXX` range, then `default`; an unknown status never cascades into
invented body or header violations. A declared response header is checked
for presence when `required`, and a present header with a `schema` is decoded
with the `simple` style (`explode` as declared, optional whitespace around
the commas of a multi-valued array or object header dropped) and validated in
the response direction (`response.header.schema`,
`response.header.serialization`); a
`content`-form Header Object or a non-`simple` style fails closed as
`response.header.unsupported`, a `Content-Type` header declaration is ignored
as the specification requires, and a schema-less declaration asserts presence
only. `readOnly`/`writeOnly` properties are applied directionally — see
[Checking one schema](#checking-one-schema) for what that means. Root-level `security` is inherited by operations, an
explicit empty `security` list marks an operation anonymous, and credential
acquisition stays in the generator package.

`validateResponse()` validates a response fixture by operation identity without
requiring a live request. Unknown operation keys produce a single structured
`response.operation.unknown` violation.

Request bodies with `application/x-www-form-urlencoded` are decoded using the
same form parameter rules as query parameters, and a property that declares an
`encoding` content type carries a whole document instead: a JSON media type is
decoded and validated against the property schema, any other is validated as
the string it already is. A property whose `encoding` says `style: deepObject` is
read by the bracket rules above, and its `contentType` is ignored.
`multipart/form-data` bodies support bounded part
parsing, JSON and binary parts, repeated array parts, and per-property
`encoding` content types and headers — a declared part header must be present
when `required` and must satisfy its schema, read with the `simple` style like
a request header parameter. Without an `encoding` content type a part defaults
to `text/plain` for primitives, `application/octet-stream` for binary strings,
`application/json` for objects, and for arrays to the default of the item type.
Unsupported styles, malformed boundaries, duplicate scalar parts, and invalid
part content fail closed as `request.body.decode`.

A parameter name that occurs more than once, where its style admits a single
value, is a violation rather than a value. `?n=5&n=999` is a well-formed query
whose meaning depends on the runtime — PHP keeps the last occurrence, Go the
first, Node both — so reading either one would let a request satisfy the
contract with one value and hand the application another. An exploded list is
untouched: repeating the name is what that style means.

A `content` map is matched by specificity, not by the order its keys were
written in: an exact `type/subtype` wins over `type/*+suffix`, which wins over
`type/*`, which wins over `*/*`; only equally specific keys are settled by
declaration order. Declaring a wildcard above an exact media type therefore
says the same thing as declaring it below one.

A declared non-JSON media type on either side (`text/plain`, `text/csv`,
`application/octet-stream`, ...) is validated as far as its schema allows:
without a schema the body is opaque and passes; with a string-typed schema
(`type: string`, with `minLength`/`maxLength`/`pattern` and any asserted `format`) the raw
payload is validated as that string value (`request.body.schema` /
`response.body.schema`); any other schema (an XML object, for example) cannot
be evaluated against an undecoded payload and fails closed as
`request.body.unsupported` / `response.body.unsupported`. An undeclared media
type stays `request.body.media_type` / `response.body.media_type`.

A response that declares a schema and arrives with an empty body produces
`response.body.missing`, the mirror of `request.body.missing`. The statuses
that carry no body by definition are excluded: `204`, `304`, and every response
to a `HEAD` request, as is a media type entry that declares no schema or the
unconstrained boolean one.

Body validation reads seekable PSR-7 streams from the beginning and restores
their original position, including when reading fails. A body that needs
validation but is non-seekable is not consumed: it produces
`request.body.non_seekable` or `response.body.non_seekable` instead.
Bodies larger than the configured `messageBodyBytes` (1 MiB by default)
produce the corresponding `request.body.too_large` or `response.body.too_large`
violation, which says the body was not read rather than that it was wrong.
A JSON body is decoded with a nesting budget of 64 levels; one nested deeper
is reported as `request.body.json` / `response.body.json` — the decoder cannot
tell a budget overrun from malformed JSON, so the code says "not valid JSON"
where "not read" would be more precise. The budget is not configurable.
`ValidationResultFormatter` renders every violation in stable order with
bounded fields, depth, item counts, and expected/actual values, and the
`keyword` line where one is set. A value is rendered only where its name
can be checked: a violation of the body as a whole — the instance path
`$` — is redacted wholesale, because its member names are the
application's and there is no name to check, and so is a cookie, which is
a credential carrier by definition whatever the document named it, and an
`in: querystring` value that stayed a string, which is the whole query. A body
violation that names its member is rendered like a parameter: any member
whose name matches the credential pattern (`authorization`, `api_key`,
`token`, `secret`, `password`, `cookie`) is replaced, and a member or
parameter whose own path matches is redacted outright — `$.age` renders
`-1`, `$.password` and `$.user.token` render `[redacted]`.
`ContractViolation` uses the same rendering.

### Checking one schema

`Contract::accepts()` answers, for one Schema Object of this document, the
question validation asks of it: does this value satisfy it? It is the same
compiled schema and the same backend `validateRequest()` and
`validateResponse()` use, and the contract's compilation cache is reused, so
checking many values against one schema compiles it once.

```php
use Rasuvaeff\OpenApiContract\SchemaDirection;

$schema = $contract->operation('pets.create')->parameters[0]['schema'];

$contract->accepts(42, $schema);                             // request direction
$contract->accepts($value, $schema, SchemaDirection::Response);
```

The direction is not decoration. A `readOnly` property is not required on a
request and a `writeOnly` one is not required on a response: before the value
is judged, the property loses its `required` entry for the foreign direction
and keeps its subschema — it stays declared and typed, so a request that
carries a `readOnly` `id` is judged by `id`'s schema and a closed object
(`additionalProperties: false`) still admits it, exactly as both
specifications have it ("the required will take effect on the response
only"). The rewrite recurses through `properties`, `patternProperties`,
`propertyNames`, `items`, `prefixItems`, `contains`, `dependentSchemas`,
`unevaluatedProperties`, `unevaluatedItems`, `additionalProperties`, the
conditional keywords (`if`, `then`, `else`), the composition keywords and
`$defs`, leaves `not` alone, and
is what makes the same value and the same schema answer differently in the two
directions.

`SchemaDirection::foreignFlag()` names the flag whose properties the direction
does not own: `readOnly` for a request, `writeOnly` for a response.

The rewrite itself is exported, so a consumer that builds values for one
direction builds them against the schema they will be checked by rather
than against a copy of the rule:

```php
$check = new SchemaCheck();
$requestSchema = $check->effective($schema, SchemaDirection::Request);
```

`effective()` returns exactly what the validators compile — a fixed point of
itself, dialect-independent, with every member it does not read passed through
as written.

The value is judged as the backend reads JSON: an object is a `stdClass`, the
way `json_decode()` produces one without `associative: true`. An associative
PHP array is a JSON *array*, which no `type: object` schema admits. A
parameter travels as a string on the wire and is decoded before it is judged,
so pass the decoded value rather than the wire spelling.

A consumer holding an `Operation` and no contract uses `SchemaCheck`, naming
the dialect the operation carries:

```php
use Rasuvaeff\OpenApiContract\SchemaCheck;

$operation = $contract->operation('pets.create');
$check = new SchemaCheck();

$check->accepts($value, $schema, $operation->dialect);
```

`Operation::$dialect` is filled by compilation from the document's `openapi`
version (`SchemaDialect::OpenApi30`, `OpenApi31` or `OpenApi32`), because
the dialect decides how a schema is read: 3.0 spells nullability as
`nullable: true` and the exclusive bounds as booleans, 3.1 and 3.2 as a type union and
as numbers. A schema a dialect cannot read raises `InvalidContract` rather
than being silently read as something else.

Two things a hand-written schema can meet that a document schema cannot,
because the compiler settles them at load time. A `$ref` is resolved only
inside the schema itself (`#/$defs/…`); a reference to `#/components/…`, to
another file or to a URL raises `InvalidContract`. A schema that cannot be
encoded as JSON — `NAN`/`INF`, malformed UTF-8, more than 512 levels of
nesting — raises `InvalidContract` too, as does a list where an object was
expected. The compilation cache behind both methods is keyed by the schema
and never evicts: a `Contract` holds finitely many schemas, but a
`SchemaCheck` fed an unbounded stream of distinct schemas grows with it —
keep one per document, not one per generator.

`SchemaCheck::isMultipleOf($value, $divisor)` is the `multipleOf` verdict
itself, static and exported for a consumer that has to predict it — a
generator deciding whether the `number` branch of a `oneOf` admits an integer
it is about to keep on the `integer` branch asks this instead of keeping a
second copy of the rule. It judges on the decimals the two numbers spell
(`64.1` is a multiple of `0.1`, `64.10000000000001` is not), exactly, on
every machine.

`SchemaCheck::assertsFormat($type, $format)` says whether a `format` is an
assertion the contract checks on a value of that JSON type or an annotation
it ignores: `date-time`, `email`, `uuid`, `hostname` on a string and
`int32`/`int64` on an integer are assertions; `phone`, `byte`, `binary`,
`password` and a format of the document's own are annotations, and any
string satisfies them. It reads the validator's own format list, so a
generator deciding whether a plain string will do asks this rather than
keeps a copy.

### PSR-15 middleware

`ContractMiddleware` validates every incoming request against the contract
from inside a PSR-15 pipeline. What happens on a violation is a closure you
choose — it receives the violation list and the request, and answers either
a PSR-7 response (which short-circuits the pipeline) or `null` (which lets
the request through):

```php
use Rasuvaeff\OpenApiContract\ContractMiddleware;

// Observe-only: nothing is blocked, the default handler is a no-op. The
// default observes silently — the package ships no PSR-3 dependency and
// records nothing by itself; wire a closure like the one below for log-only.
$observe = new ContractMiddleware($contract);

// Strict: a violating request never reaches the handler and is answered
// with 400 and an application/problem+json body built from the stable
// violation fields.
$strict = ContractMiddleware::strict($contract, $responseFactory);

// Your own policy: log, count, answer 429 — or return null to pass through.
$custom = new ContractMiddleware(
    $contract,
    static function (array $violations, $request): ?ResponseInterface {
        $logger->warning((new ValidationResultFormatter())->format(new ValidationResult($violations)));

        return null;
    },
);
```

The strict 400 body carries each violation's `code`, `operation`, `location`,
`instancePath` and `message` — never `expected`/`actual`, whose redaction
rules belong to the formatter and would not survive a raw JSON dump.
Response validation is deliberately not part of the middleware: a middleware
cannot reject a response without swallowing the application's answer, so the
double-pass belongs to the caller (`validateExchange()` after the handler) or
to the CLI runner below.

### CLI fixture runner

`bin/openapi-contract` validates a directory of JSON fixtures against one
contract document and answers a CI-friendly exit code:

```bash
vendor/bin/openapi-contract openapi.yaml tests/api-fixtures
```

Each `*.json` fixture in the directory is one message — a request alone, or
a whole exchange:

```json
{
    "request": {
        "method": "GET",
        "uri": "https://api.test/pets/7",
        "headers": {"X-Tenant": "public"},
        "body": "..."
    },
    "response": {
        "status": 200,
        "headers": {"Content-Type": "application/json"},
        "body": "{\"id\":7}"
    }
}
```

`headers` and `body` are optional on both sides; drop the `response` member
to validate the request alone. The report is one `PASS`/`FAIL` line per
fixture (sorted by file name) with the formatter's rendering indented under
each failure, and a final `N passed, M failed` summary. Exit codes: `0` —
every fixture holds; `1` — a fixture violates the contract or is itself
malformed; `2` — misuse (bad arguments, an unloadable contract, a directory
with no `*.json` fixtures — fail closed, an empty run must not look green).

### Violation codes

The complete set. A code is a stable identifier callers may switch on; the
message text `ValidationResultFormatter` renders beside it is a diagnostic and
may be reworded in any release, so pin codes rather than text.

| Code | Raised when |
|---|---|
| `request.operation.unknown` | no operation matches the request, or `validateWebhook()` was given a name or method the document does not declare |
| `request.server.mismatch` | the path matches, but no declared server does |
| `request.parameter.missing` | a `required` parameter is absent |
| `request.parameter.duplicate` | a name carries more than one value where its style admits one |
| `request.parameter.serialization` | a parameter value cannot be deserialized in its style |
| `request.parameter.schema` | a parameter value does not satisfy its schema |
| `request.body.missing` | a `required` body is empty |
| `request.body.media_type` | the body's media type is not declared (or the body declares no content) |
| `request.body.json` | a JSON body does not parse |
| `request.body.decode` | a form, multipart or sequential body cannot be decoded as declared |
| `request.body.schema` | the body does not satisfy its schema — one violation per failing member, with `keyword` |
| `request.body.unsupported` | a non-JSON, non-form media type carries a schema no undecoded payload can be judged against |
| `request.body.too_large` | the body is over the configured `messageBodyBytes`, so it was not read |
| `request.body.non_seekable` | the body stream cannot be rewound, so it is not consumed |
| `request.body.unreadable` | the body stream reports more data and then reads none |
| `response.operation.unknown` | `validateResponse()` was given an operation key the contract does not have |
| `response.status.invalid` | the status is not an HTTP status code (outside 100-599) |
| `response.status.mismatch` | the status is valid but the operation declares no response for it |
| `response.header.missing` | a `required` response header is absent |
| `response.header.serialization` | a response header value cannot be deserialized |
| `response.header.schema` | a response header value does not satisfy its schema |
| `response.header.unsupported` | a Header Object uses `content` or a style other than `simple` |
| `response.body.missing` | a response that declares a schema answered with nothing |
| `response.body.media_type` | the response media type is not declared |
| `response.body.decode` | a sequential or multipart body of an OpenAPI 3.2 response cannot be read item by item |
| `response.body.json` | a JSON response body does not parse |
| `response.body.schema` | the response body does not satisfy its schema — one violation per failing member, with `keyword` |
| `response.body.unsupported` | as `request.body.unsupported`, on the response side |
| `response.body.too_large` | the response body is over the configured `messageBodyBytes`, so it was not read |
| `response.body.non_seekable` | the response body stream cannot be rewound |
| `response.body.unreadable` | the response body stream reports more data and then reads none |

Where the strictness stops is deliberate: this package checks what a verdict
about a message depends on, and does not check what only affects
documentation. A missing `url` on a server, a security scheme without the
fields its type requires, an OpenAPI 3.0 operation without `responses` — all
refused, because validation cannot proceed without them. From 3.1 on
`responses` is optional: an operation without it declares no status, so its
requests are validated and every response is `response.status.mismatch`. A
`responses` that is present and names no response is refused in every version. A Response Object without its
REQUIRED `description`, or an `encoding` declared on a media type the
specification does not apply it to — accepted, because neither changes a
verdict. Reach for a linter for the rest.

Three divergences from the specification are deliberate and pinned:

| Where | The specification | This package |
|---|---|---|
| A percent-encoded delimiter inside a `pipeDelimited` or `spaceDelimited` value | `\|` and space MUST be percent-encoded inside a value, so `?ids=a%7Cb` is the single element `a\|b` | folds the encoded form into the delimiter and reads two elements — which is what a PHP application reading the same query does, and agreeing with the application is the point of a validator. A value containing the delimiter cannot be expressed |
| A Header Object carrying `name` or `in` | both MUST NOT be specified | ignored, not refused: the header's name comes from the map key either way |
| `example` and `examples` on the same object | mutually exclusive | both are kept as annotations and handed to consumers; the validator reads neither |

`deepObject` is not among them: `f%5Ba%5D=1` and `f[a]=1` are the same
parameter here and in PHP's own query parsing, and what is read beyond an
object of scalars is a case the specification leaves undefined.

Five keywords are accepted and never read for a verdict, because none of
them changes one this package can give: `allowEmptyValue` (its meaning is
undefined by the specification, and a parameter with an empty value is
judged by its schema), `discriminator` (a hint for consumers choosing
among `oneOf` branches; the branches themselves are still evaluated, and
the hint decides only which branch's failures are reported — see
[Validating exchanges](#validating-exchanges)), `xml`, `externalDocs` and
`deprecated`. They are kept as written on the compiled operation.

#### Formats

`format` is asserted where the backend has a checker and is an annotation
everywhere else — a value with an unknown or unchecked format is never
rejected for it:

| Type | Asserted | Annotation only |
|---|---|---|
| `string` | `date`, `time`, `date-time`, `duration`, `uri`, `uri-reference`, `uri-template`, `regex`, `ipv4`, `ipv6`, `uuid`, `email`, `hostname`, `idn-hostname`, `idn-email`, `iri`, `iri-reference`, `json-pointer`, `relative-json-pointer` | `byte`, `binary`, `password`, and any other value |
| `integer` | `int32` (−2³¹ … 2³¹−1), `int64` (−2⁶³ … 2⁶³−1; a value that overflows PHP's integer arrives as a float and is judged by magnitude) | any other value |
| `number` | — | `float`, `double`, and any other value |

## Compatibility policy

What a version number promises from 1.0 on.

| # | Subject | Promise |
|---|---|---|
| 1 | **Scope** | The public API is every type marked `@api`, without its members marked `@internal`. Everything `@internal` may change in any release. |
| 2 | **Violation codes** | A code keeps its name and its meaning within a major version. A new code is a minor release, so give a `match` over codes a default. |
| 3 | **Verdicts** | The verdict follows the OpenAPI and JSON Schema specifications. Where a release corrects one, a document or a message that used to pass may be refused, or the reverse. That is a patch or a minor release, named in the changelog. |
| 4 | **Diagnostics** | Message texts, the `expected` and `actual` of a violation, and how many violations one failure yields may change in a minor release. |
| 5 | **Constructors** | Constructors of `@api` classes only grow at the end, by parameters with a default. Use named arguments. |
| 6 | **Compiled shapes** | The arrays `Operation` and `Contract` expose (`CompiledParameter`, `CompiledRequestBody`, `CompiledResponses`, `CompiledSecurityScheme`) may gain keys in a minor release. |
| 7 | **OpenAPI versions** | Support for a new OpenAPI version, with its case in `SchemaDialect`, is a minor release. |
| 8 | **PHP** | Support for a newer PHP is a patch. Dropping a PHP version is a major release. |

## Security

**Declared `security` is not enforced.** Requirements are compiled, and a
requirement naming an undeclared scheme fails the document — but a request
missing its API key validates clean. This package checks the shape of an
exchange against the contract, not the authorization of the caller; putting
credentials on a request belongs to `rasuvaeff/property-testing-openapi`, and
enforcing them belongs to the application's middleware.

Unsupported contract semantics are never ignored: versions, dialects,
references, serialization styles, and schema assertions outside the support
matrix fail closed, and a declared constraint this package cannot evaluate is
reported rather than skipped. What it *can* evaluate, it evaluates: a schema
form it does not recognise is handed to the backend instead of being dropped,
because silently unchecking part of a contract is the one failure a validator
must never produce. User-supplied documents and message bodies are read with
byte and JSON-depth budgets, and diagnostics render expected/actual values
in bounded form without exposing credential parameters or body members
whose name matches the credential pattern.

A `pattern` keyword is a regular expression from the document, and the
validation backend runs it with `preg_match`. A contract is a trusted input —
it is your document, not your traffic — but if you compile documents supplied
by someone else, note that a catastrophically backtracking pattern is theirs
to choose. PHP's `pcre.backtrack_limit` bounds each match and a match that
hits the limit fails closed rather than hanging.

## Examples

Runnable scripts live in [examples/](examples/README.md).

Schema compilation is cached per `Contract`: the directional rewrite, the JSON
round trip, and the backend's own parse happen once per distinct schema,
direction and dialect rather than once per validated message. A contract
offers the same handful of schemas on every request, so this is where the cost
belongs — `composer bench` measures the difference.

## Development

```bash
make install
make build
make release-check
```

Tests use property-based checks for laws and serialization round-trips, and a
differential corpus pins verdict agreement with
`league/openapi-psr7-validator`. A second committed corpus resolves the same
multi-file document trees through `cebe/php-openapi` (dev-only OAS 3.0 oracle)
and pins the deliberate divergences: our depth budget rejects deep chains the
oracle inlines, and the cross-file cycle that hangs the oracle is a fast,
stable error here. The backend decision and executable corpus status are
recorded in [FEASIBILITY.md](FEASIBILITY.md).

## License

BSD-3-Clause. See [LICENSE.md](LICENSE.md).
