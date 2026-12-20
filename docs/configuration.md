# Run the development preview

MOSAIC reads `config/mosaic.yaml` on each request. By default the registry is
empty. Health probes are public. All other endpoints require a bearer key.
Use HTTPS and keep the Symfony development server on loopback.

## Create a local profile

For a fresh checkout, copy the examples to the following paths. Keep existing
local configuration if you already created it.

```sh
mkdir -p config/mosaic
cp -n docs/examples/mosaic.yaml config/mosaic.local.yaml
cp -n docs/examples/weather.yaml config/mosaic/weather.yaml
```

Generate a random key in a private shell. Keep the key in your client or a
password manager. The second command prints only its SHA-256 verifier.

```sh
key="$(php -r 'echo bin2hex(random_bytes(32));')"
printf '%s' "$key" | php -r 'echo hash("sha256", stream_get_contents(STDIN)), PHP_EOL;'
```

Add the following settings to the ignored `.env.local`. Replace the placeholder
with the 64 lowercase hexadecimal characters from the previous command.

```dotenv
MOSAIC_CONFIG=mosaic.local.yaml
MOSAIC_ALEX_HASH=replace_with_verifier
```

Use a new random key per account. Passwords are unsuitable for these verifiers.
Set `DEFAULT_URI` to the public HTTPS origin when serving a different hostname.
MCP accepts localhost, loopback and that configured host. Forward the
Authorization header from the web server to PHP. Keep secrets in the process
environment or `.env.local`. Check that PHP receives the same values through
both the CLI and the web server.

```sh
php bin/console mosaic:validate
base=https://127.0.0.1:8000
curl --fail "$base/readyz"
curl --fail -H "Authorization: Bearer $key" "$base/openapi.json"
curl --fail -H "Authorization: Bearer $key" --json '{"search":"forecast"}' "$base/api/list"
```

Use the local server's actual URL and a trusted development certificate.
The example uses a reserved domain. Search and help work offline. To execute
`wt_forecast`, replace the server URL with your own compatible endpoint.
For MCP clients, set the URL to `/mcp` and configure the same bearer key.

## Declare services

Use [the schema](../resources/mosaic.schema.json) for the accepted keys.
Set `MOSAIC_CONFIG` to a YAML path relative to `config/`. Each `file` entry in
`users`, `connections`, `tools` or `help` loads a file containing the same list key.
Includes use that same root even when nested. The loader rejects cycles, YAML
aliases and paths outside the root. Jinja rendering belongs in Ansible.

For HTTP connections, declare a fixed HTTPS server and a list of operations
as in [weather.yaml](examples/weather.yaml). GET maps properties to query
parameters. POST sends a JSON object. The input contract accepts scalar
properties with optional length or numeric bounds. No input contract means
no arguments. Responses must be JSON or empty. Redirects are disabled.
Operators can deliberately target internal services. Restrict write access
to configuration and control outbound traffic at the host.

To add a remote MCP service, append an entry like this under `connections`.
Omit `auth` for an anonymous upstream. A configured bearer token is a separate
service credential shared by all callers allowed to use that service.

```yaml
connections:
  - id: git
    type: mcp
    name: Git
    prefix: gh
    server: https://git.example.org/mcp
    auth:
      type: bearer
      credentials: '%env(GIT_SERVICE_TOKEN)%'
    permit: [developers]
    discovery:
      interval: 60
      scope: personal
    tools:
      - match: "list_*"
      - name: create_issue
        state: hold
```

The unique service prefix has one to four lowercase letters or digits. Use
unprefixed names in configuration and qualified names like `gh_create_issue`
in client calls. Omit `tools` or use an empty list to admit all discoverable
operations to policy evaluation. With selectors, use disjoint names or globs.
An overlap blocks the listing. Discovery never writes configuration.

The global policy defaults to `deny`. A matching `deny` group vetoes every grant.
Each nonempty `permit` list must match. A matching grant precedes the fallback
policy. The nearest policy applies if no explicit group rule resolves access.
`policy: hidden` on a service or tool suppresses it. Use `state: hold` to keep
an otherwise permitted operation visible but blocked even after a group grant.

## Refresh and export

A search, service lookup or OpenAPI request loads the relevant catalogs.
The default refresh interval is 60 minutes. Zero keeps a successful listing
until manual refresh or cache loss. Personal cache keys include the caller,
groups and upstream credential version. Use `shared` only if every caller
sees the same upstream definition. Access checks always run locally.

```sh
php bin/console mosaic:discover git --user=local-alex --diff --dry-run
php bin/console mosaic:discover git --user=local-alex --format=yaml
php bin/console mosaic:discover --user=local-alex --format=json
```

The command requires a local user ID and applies the current selectors and
permissions. A single service produces a reusable `tools` list. Without a
service, output is keyed by service ID. `--diff` compares visible names with
the cached listing. `--dry-run` still contacts the service but leaves the
discovery cache unchanged. Check the exit status before accepting any output.
An empty single-service export fails because importing an empty list would
enable every discovered name. Review the output before changing access rules.

A request holding the catalog lock refreshes it synchronously. Other readers
can use a complete snapshot for up to five minutes after expiry. Cold readers
receive a retryable error. A search across services reports failures under
`unavailable`. OpenAPI uses `x-unavailable`. Restarting PHP or clearing the
Symfony container is unnecessary for changes to the gateway YAML.

## Endpoints and limits

| Endpoint | Behavior |
| --- | --- |
| `GET /healthz` | Process liveness |
| `GET /readyz` | Local configuration and environment validation |
| `POST /mcp` | Streamable HTTP with SDK-managed protocol handling |
| `GET /openapi.json` | Private OpenAPI 3.0.3 document for this caller |
| `POST /api/{operation}` | One of the five gateway tools, with a JSON object |
| `POST /api/tools/{qualifiedName}` | Direct call with the operation's JSON arguments |

Use `{}` for operations without inputs. The gateway limits requests to 256 KiB
and 120 attempts per minute per client IP. HTTP responses and individual MCP
messages from upstreams are limited to 1 MiB. Activity history keeps the last
20 events in a per-user cache with a one-hour idle timeout. `status` reports
the last observed call per service without making health probes. Configure
the Symfony logger to retain info-level events if you need an audit trail.
