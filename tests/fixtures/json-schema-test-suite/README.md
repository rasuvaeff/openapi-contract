# JSON Schema Test Suite

A verbatim copy of `validation/tests/` from
[json-schema-org/JSON-Schema-Test-Suite](https://github.com/json-schema-org/JSON-Schema-Test-Suite)
at `b66285956f2f5aa6115e2a320061a6151672c0c6` (MIT, see `LICENSE`), without the
`format-*` files: in Draft 2020-12 `format` is an annotation unless asked
otherwise, and what the backend asserts depends on its version and on `ext-intl`.

`known-divergences.json` lists the cases `SchemaCheck` answers differently:

| Value | Meaning |
|---|---|
| `accepted` | the suite calls the value invalid, we accept it |
| `rejected` | the suite calls the value valid, we reject it |
| `refused` | the schema is refused with `InvalidContract`: fail closed, not a wrong verdict |

Why they are there:

- `unevaluatedItems.json`, `unevaluatedProperties.json`: wrong verdicts of the backend, #228.
- `optional/ecmascript-regex.json`: patterns are read as PCRE, #229.
- `optional/bignum.json`: `json_decode()` turns numbers beyond the range of PHP's
  own into floats before they get here.
- `refused`: keywords outside the support matrix, dialects other than Draft
  2020-12, references to `http://localhost:1234`, and schemas the backend cannot
  compile.

Remove an entry when its case is fixed. Do not add one to make the test green
without knowing why the verdict changed.
