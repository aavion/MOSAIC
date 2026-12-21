# MOSAIC review notes

The [configuration guide](configuration.md) covers the working preview.
The [design](concept.md) also describes features that still need implementation.

## Package decisions

The server runs PHP 8.6.1 and Composer 2.9.5. Symfony 8.2 in the existing lock
requires at least PHP 8.4.1. Composer resolves against that minimum to avoid
accidentally requiring PHP 8.6. The project keeps the existing Symfony skeleton
packages. The package license now matches the repository's MIT license.

| Choice | Reason and trade-off |
| --- | --- |
| [league/commonmark](https://commonmark.thephpleague.com/2.x/security/) 2.10.15, BSD-3-Clause | Renders release notes with raw HTML escaped and bounded nesting. Adds four transitive packages. The five packages use about 2.4 MiB on the development machine. |
| [mcp/sdk](https://github.com/modelcontextprotocol/php-sdk) 0.10.0, Apache-2.0 | Provides client and server transports, explicit tool registration, protocol validation and pagination types. Brings PSR and PHPDoc dependencies. Review minor updates while the API is pre-1.0. |
| Symfony PSR HTTP Message Bridge 8.2.2 and Nyholm PSR-7 1.8.3, MIT | Connect Symfony requests to the SDK. The Symfony MCP bundle 0.15.0 requires SDK 0.9.x. Direct integration permits 0.10.0. |
| Opis JSON Schema 2.6.3, Apache-2.0 | Also used by the SDK. Reuse it for YAML structure and selected tool inputs. |
| Symfony HttpClient 8.2.2, Cache 8.2.2, Lock 8.2.1, RateLimiter 8.2.1 and Clock 8.2.0, MIT | Limit HTTP requests, isolate file-backed state and control time in tests. No database or additional daemon. |
| League OAuth2 Server 9.5.0, Defuse PHP Encryption 2.4.0 and League URI Interfaces 7.10.1, MIT | League handles code, PKCE and refresh grants. A per-grant Defuse key and encrypted repositories support opaque access tokens. Parse raw form pairs before duplicate keys can be merged. |
| League OAuth2 Client 2.10.0, Guzzle 8.8.1 and Guzzle PSR-7 3.7.0, MIT | External authorization and token exchange use League's HTTP stack. Bound requests and disable redirects. Ordinary upstream calls still use Symfony HttpClient. |
| Firebase PHP-JWT 7.3.1, BSD-3-Clause | Verify RS256 ID tokens against the configured issuer's published keys. |
| Symfony LDAP 8.2.1, MIT | Production installations include the directory adapter and require PHP's LDAP extension. The component adds about 81 KiB of files. Its dependencies are already part of the production installation. Directory sign-in remains opt-in. |
| PHPUnit 12.5.50, BSD-3-Clause, and Symfony BrowserKit 8.2.2, MIT | Exercise PHP 8.4-compatible unit tests and HTTP requests. CSS selectors are unnecessary for these tests. |
| devizzent/cebe-php-openapi 1.1.6, MIT, development only | Independently parses generated OpenAPI 3.0 documents. The original cebe/php-openapi 1.8.0 excludes Symfony YAML 8. The fork brings a second schema validator, kept out of production. |

The locked runtime and development dependencies passed `composer audit --locked`
during setup. Review advisories and upstream support before deployment and
after each dependency update. Composer 2.9.5 itself emits a PHP 8.6
`spl_object_hash` deprecation. PHPUnit runs without that warning.

## OpenAPI import

The importer covers an [explicit subset](configuration.md#import-an-openapi-service)
of [OpenAPI 3.0](https://spec.openapis.org/oas/v3.0.4.html#operation-object)
and [OpenAPI 3.1](https://spec.openapis.org/oas/v3.1.1.html#operation-object).
It reads operation inputs and binds them to the operator's API base. Full
document validation and upstream response schema validation are outside this
preview. The generated client document still targets OpenAPI 3.0.3.

PHP JSON and Symfony YAML preserve the distinction between maps and lists.
The importer resolves only local component references in supported positions.
The independent test parser stays in development. Its file reader can resolve
external references and its object model targets 3.0. Opis checks input
schemas and request arguments with default insertion disabled. This change
adds no production dependency.

A skipped operation contributes only its name and a reason code to the
cached listing. Use `mosaic:discover --report --dry-run` with a service and
user to review compatibility before export. The report can contain descriptions
and examples of user-facing values. Treat upstream text as untrusted.

## Workflow and status page decisions

Workflow definitions are data. The runner resolves whole JSON values and
uses strict equality for optional steps. Each call goes through the gateway
and the existing validators. There is no expression evaluator, background
queue or persisted workflow state. A selector can refer to an operation
that only becomes available when the upstream responds. Such a failure
can happen after earlier steps have already run.

The status page and readiness probe share a local check. The HTML response
stays accessible when configuration fails. Only the probe changes the HTTP
status to 503. CSS, the illustration, the mark and the Outfit font are local.
The font's [license](../public/assets/outfit-LICENSE.txt) ships with the files.

## Decisions for the next iteration

1. **Compatibility.** Review a redacted specification from a real service.
   Use the skipped operations to prioritize support for additional input
   formats, parameter styles and schema composition. Keep validation consistent
   across MCP, HTTP and the generated client document.
2. **Workflow recovery.** The [workflow guide](workflows.md) describes the
   partial result and the limits shared across nested calls. A timed-out
   write can have an unknown outcome. Review idempotency support per
   upstream before considering any replay mechanism.
3. **Provider compatibility.** Run the [OIDC example](examples/oidc.yaml)
   against a test Authentik application with a dedicated account. Confirm
   the exact issuer, callback, signed key ID, UserInfo mappings and scopes.
   Remove a group and verify access changes after the configured TTL.
   Test the downstream client's DCR metadata, PKCE, resource parameter,
   refresh and revocation. Test exchange only where the provider enables it.
4. **Operations.** A malformed local configuration makes the gateway
   unavailable until corrected. This conservative behavior protects access
   decisions. A failed remote discovery affects only its service. Determine
   whether independent configuration errors need finer isolation.
5. **Maintenance.** The YAML cache versions whole files. Keep independent
   sections in separate files. The cache stores no resolved secrets.
   Evaluate cleanup of superseded discovery entries with interval zero,
   and bound aggregate latency when many cold services are queried at once.

## Verification scope

Local tests use synthetic keys, mocked HTTP exchanges and a fake clock.
They include a catalog of 1,001 tools, a competing refresh, failed pagination,
credential rotation, access changes, export and reimport. The OpenAPI checks
cover local file replacements, remote redirects and stream limits, invalid
component references, held operations and nested JSON payloads. Workflow
tests cover two identities, revoked access, cycle and limit checks, skipped
and denied steps, and a failed write with exactly one attempt. A separate local
production installation was checked over HTTP with synthetic credentials.
It accepted a changed hold rule on the next request and failed closed on
invalid YAML policy. A production installation also picked up a new root
tool and its removal on the next request. Chromium checks covered mobile
and desktop layouts, keyboard refresh and the unavailable state.

The authentication tests cover signed OIDC responses, explicit OAuth
endpoints, LDAP binds, client registration, consent, refresh rotation,
revocation and group removal. Tests also cover credential ownership,
exchange refusal, secret echoes, simultaneous single-use requests and
interrupted vault writes. A production installation without development
packages served metadata, registration and consent. The vault rotation
command verified the records again with only the new key.

Assistant tests capture a simulated Chat Completions exchange, including the
optional inline response function and a plain-text fallback. They check
permission changes against cached catalogs, denied and hidden names, mapped
groups, credential echoes, prompt limits and suggestions outside the supplied
catalog. Two questions use the same catalog prefix with 1,001 tools.
Check the configured gateway's support for the example model and function
format before enabling it for users.

No real IdP, external service, ChatGPT or Aster account
was connected. The CI matrix still needs to run on GitHub.

## Release rehearsal

A local production copy of `3352aab` ran on PHP 8.6.1 with debug disabled
and CLI OPcache enabled. A loopback HTTPS fixture served 1,001 typed
MCP operations in two pages of 500 and 501. Each transport used five
new callers. Each caller made a cold request and a warm repeat with
personal caching. The table shows median client time, highest PHP heap
usage per gateway request and upstream HTTP requests per lookup.

| Request | Median | Peak heap | Upstream requests |
| --- | ---: | ---: | ---: |
| MCP `list` with limit 3, cold | 197.22 ms | 5.63 MiB | 4 |
| MCP `list` with limit 3, warm | 10.26 ms | 3.28 MiB | 0 |
| OpenAPI document, cold | 198.02 ms | 7.47 MiB | 4 |
| OpenAPI document, warm | 11.17 ms | 6.53 MiB | 0 |

Cold requests initialize the upstream, send the initialization notification
and retrieve both pages. The PHP MCP SDK discovered five gateway tools
without upstream traffic. The independent OpenAPI reader validated 1,006
operations outside the timed request. Both clients selected the same tool,
made one upstream call each and returned matching results. These numbers
describe the local fixture. No tuning or production latency target follows
from this run.

Two clean installations used production dependencies and synthetic
credentials. The test stopped and restarted the web process, restored
the vault into a second installation and recovered the original value.
A wrong key failed verification. Publishing one changed YAML file put
a service on hold and denied its direct call with HTTP 403. An unrelated
catalog snapshot kept its inode, modification time and contents. An invalid
candidate left the active configuration intact. Restoring the previous
root YAML restored access. The test applied the file operations locally
without a live Semaphore deployment.

The Composer license matches the MIT license at the repository root.
The security policy covers the development series and private reporting.
The public issue tracker, security advisory page and contact page returned
HTTP 200. No report was submitted.

## Release notifications

The public status page sends the project name, numeric version and
optional channel suffix. Cached results, ETags and refresh locks
are separate for each source and `check` value. The service combines the
changelog. MOSAIC renders Markdown links and images as labels and shows
notes larger than 32 KiB as escaped text. The server never probes the
download page.

Tests cover conditional requests, a concurrent refresh, a failed first
request, a malformed replacement, the stable default, numeric comparison,
cross-channel releases and empty results. Chromium exercised closed and
expanded notes with keyboard and pointer input at widths from 320 to
1,440 pixels. The browser tests used sample releases and a test download URL.

With JavaScript disabled, Chromium submitted the footer button by mouse,
keyboard and touch at widths of 320, 390, 1,024 and 1,280 pixels. The
page showed the update check time. Repeated clicks within 30 seconds
showed the same time. **Check again** returned to the normal status page.

A separate live check for `0.1.3-dev` returned one changelog covering
`0.1.4` through `0.1.7`. The check for `0.1.8-dev` returned an empty
project map. Both requests returned HTTP 304 when repeated with their
ETags.
