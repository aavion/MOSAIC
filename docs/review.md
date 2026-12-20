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
| [mcp/sdk](https://github.com/modelcontextprotocol/php-sdk) 0.10.0, Apache-2.0 | Provides client and server transports, explicit tool registration, protocol validation and pagination types. Brings PSR and PHPDoc dependencies. Review minor updates while the API is pre-1.0. |
| Symfony PSR HTTP Message Bridge 8.2.2 and Nyholm PSR-7 1.8.3, MIT | Connect Symfony requests to the SDK. The Symfony MCP bundle 0.15.0 requires SDK 0.9.x. Direct integration permits 0.10.0. |
| Opis JSON Schema 2.6.3, Apache-2.0 | Also used by the SDK. Reuse it for YAML structure and selected tool inputs. |
| Symfony HttpClient 8.2.2, Cache 8.2.2, Lock 8.2.1, RateLimiter 8.2.1 and Clock 8.2.0, MIT | Limit HTTP requests, isolate file-backed state and control time in tests. No database or additional daemon. |
| PHPUnit 12.5.50, BSD-3-Clause, and Symfony BrowserKit 8.2.2, MIT | Exercise PHP 8.4-compatible unit tests and HTTP requests. CSS selectors are unnecessary for these tests. |
| devizzent/cebe-php-openapi 1.1.6, MIT, development only | Independently parses generated OpenAPI 3.0 documents. The original cebe/php-openapi 1.8.0 excludes Symfony YAML 8. The fork brings a second schema validator, kept out of production. |

The locked runtime and development dependencies passed `composer audit --locked`
during setup. Review advisories and upstream support before deployment and
after each dependency update. Composer 2.9.5 itself emits a PHP 8.6
`spl_object_hash` deprecation. PHPUnit runs without that warning.

## Decisions for the next iteration

1. **OpenAPI import.** Decide whether the initial importer should cover
   OpenAPI 3.0 alone or also 3.1. Keep remote references disabled and bind
   calls to the operator's configured server. Test a representative redacted
   specification before adding a parser to production.
2. **Schema compatibility.** The current importer accepts flat object inputs
   with scalar properties. A remote contract outside that subset rejects
   the snapshot. Determine which nested shapes and constraints matter for
   real services. Report unsupported tools explicitly if partial catalogs
   become acceptable. Never silently discard validation constraints.
3. **OAuth.** Evaluate league/oauth2-server 9.5.0 (MIT) in isolation. Its
   [authorization code flow](https://oauth2.thephpleague.com/authorization-server/auth-code-grant/)
   normally issues JWTs. Its [repository interfaces](https://oauth2.thephpleague.com/access-token-repository-interface/)
   allow storage integration. Prove one-time file-backed grants, resource
   binding, DCR and the opaque-token requirement before choosing a package.
   league/oauth2-client 2.10.0 adds Guzzle. Review OIDC support before adding
   a second HTTP stack. Neither OAuth package is installed.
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
credential rotation, access changes, export and reimport. A separate local
production installation was checked over HTTP with synthetic credentials.
It accepted a changed hold rule on the next request and failed closed on
invalid YAML policy. No real IdP, external service, ChatGPT or Aster account
was connected. The CI matrix still needs to run on GitHub.
