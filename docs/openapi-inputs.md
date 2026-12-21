# Imported OpenAPI inputs

Use [issue-filters.yaml](examples/issue-filters.yaml) as a local specification.
To try the contract, copy it under `config/mosaic/`, set `specs` to
`mosaic/issue-filters.yaml` on an OpenAPI connection and select `save_filter`.
Use a test upstream for calls. The [import guide](configuration.md#import-an-openapi-service)
covers the connection and the base URL.

## Query arrays

Pass a JSON array to MCP `call` or to the direct HTTP action. Keep the
request body under `body`. With the example's `tr` prefix the HTTP request
is `POST /api/tools/tr_save_filter` with these arguments.

```json
{
  "project": 3,
  "tags": ["open", "docs"],
  "flags": [true, false],
  "body": {"limit": 10, "link": "https://docs.example.org/issue"}
}
```

The upstream receives `POST /projects/3/filters?tags=open&tags=docs&flags=true,false`
relative to the API base. Only `limit` and `link` go in the JSON body.
An omitted `status` stays absent even though its schema describes a default.

- Query arrays use [OpenAPI form style](https://spec.openapis.org/oas/v3.0.4.html#style-values).
  The default `explode: true` repeats the parameter name. With
  `explode: false`, MOSAIC percent-encodes each value before joining values
  with literal commas.
- Items must be scalar. Omit an optional array to send no values. Both
  published contracts require at least one item for a supplied query array.
  Empty array handling in JSON bodies stays unchanged.
- Paths still take scalar arguments. Nested query arrays, object parameters,
  cookies and caller-supplied headers are unsupported.

## Schema projection

- `format: uri` requires an absolute URI string. MOSAIC treats this value
  as data and sends the request to the configured server.
- MOSAIC translates integer formats into inclusive bounds and keeps
  stricter upstream limits. `int32` allows −2,147,483,648 to 2,147,483,647.
  The validator compares bounds as floating-point values, so `int64` is
  limited to the [exact JSON integer range](https://www.rfc-editor.org/rfc/rfc8259#section-6)
  from −9,007,199,254,740,991 to 9,007,199,254,740,991. Use integer literals
  for bounds on these formats. Empty intersections fail import.
- The importer flattens compatible [`allOf` branches](https://spec.openapis.org/oas/v3.0.4.html#composition-and-inheritance-polymorphism)
  before publishing or validating the contract. A local enum reference can
  carry an outer default or length bound. Open objects can combine disjoint
  properties and required names. Each `allOf` accepts 1 to 16 branches.
  Conflicting keywords, extensions to closed objects, external references,
  `oneOf` and `anyOf` keep the operation out of the callable catalog.

## Offline import checks

Two public definitions were checked with an empty selector list, a permitted
test account and local copies of the files. Both runs used
`mosaic:discover --report --dry-run --format=json` with a mock HTTP client.
Neither made calls to the services. The same files and selectors were used
before and after the change.

| Definition | Operations | Imported at `e80efbe` | Imported after projection |
| --- | ---: | ---: | ---: |
| [authentik 2027.2.0-rc1](https://github.com/goauthentik/authentik/blob/e3adcabb1797e3c59a855262bcaacd797835c425/schema.yml) | 1,212 | 869 | 936 |
| [Swagger Petstore 1.0.27](https://petstore3.swagger.io/api/v3/openapi.json) | 19 | 6 | 11 |

The authentik report initially flagged 60 unsupported parameter types.
The source contained 56 exploded and two comma-separated form arrays.
Other parameters wrapped enum references in `allOf`. Petstore exposed
integer IDs and a repeated tag filter. All previously imported operations
remained available. The remaining exclusions were 277 input schemas,
five request bodies, one path and one parameter across both definitions.

The Petstore endpoint can change. The measured JSON file had SHA-256
`00441c05add60f28da55eb4563d3fb6bbda364ba8eb7b381e2e2c98613005c82`.
Run `php bin/phpunit --filter 'OpenApiInputsTest|OpenApiProjectionTest'`
for the local fixtures, including rejected contracts and serialized requests.
