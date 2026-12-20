# MOSAIC

**MCP Orchestration Server for APIs, Integrations and Connections**

One gateway for many services. Five tools by default.

[Configuration](docs/configuration.md) · [Workflows](docs/workflows.md) · [Design](docs/concept.md) · [Implementation plan](docs/implementation-plan.md) · [Security](SECURITY.md)

> [!NOTE]
> Development preview. Connect MCP servers, import OpenAPI 3.0 and 3.1
> operations or declare HTTP calls in YAML. Clients can use Streamable HTTP
> or an authenticated OpenAPI document with a local API key.
> The default installation accepts no credentials.

## Find a tool without loading the entire catalog

MOSAIC keeps MCP discovery small. Adding an upstream with a thousand operations
still gives the client five tools. The assistant looks up only the contracts
it needs. You can also publish selected workflows as named MCP tools.

| Tool | What the client can do |
| --- | --- |
| `status` | Check identity, visible services and the last observed call outcome |
| `list` | Browse services or search their tools |
| `help` | Read instructions, inspect a tool or request a service specification |
| `call` | Run an operation with validated arguments |
| `user` | Review the caller's profile and recent activity |

For example, the [weather configuration](docs/examples/mosaic.yaml) exposes
a forecast under the prefix `wt`. A client can send these arguments to the
corresponding MCP tools.

```text
list  {"search":"forecast"}
help  {"tool":"wt_forecast"}
call  {"tool":"wt_forecast","arguments":{"city":"Berlin"}}
```

## How it fits together

```mermaid
flowchart LR
    MCP[MCP client] -->|/mcp| Gateway[MOSAIC]
    API[OpenAPI client] -->|/openapi.json| Gateway
    YAML[YAML configuration] --> Gateway
    Gateway --> Tools[MCP servers]
    Gateway --> HTTP[HTTP APIs]
```

- **Configure with files.** Use YAML directly or render it with Ansible.
  [Inspect imported operations](docs/configuration.md#import-an-openapi-service)
  and export a tool allowlist for review in Semaphore.
- **Combine operations.** [Build a workflow](docs/workflows.md) that reads
  from multiple services and conditionally saves a result. Each step runs
  with the caller's permissions.
- **Control access.** Apply group rules to services and tools. Both transports
  check the same permissions on every call.
- **Run on one server.** Refresh catalogs on demand with Symfony Cache and
  Lock. No database, worker or cron job is required.

## Try it locally

Use PHP 8.4.1 or later, Composer 2 and the Symfony CLI.

```sh
composer install
php bin/console mosaic:validate
php bin/phpunit
symfony serve -d
```

Open the URL printed by the CLI for the public status page. Use `/healthz`
and `/readyz` for monitoring. Follow the
[configuration guide](docs/configuration.md) to create a local API key, add
a service and inspect the resulting OpenAPI document.

OAuth, LDAP, personal credentials and the optional `ask` assistant are
planned. See the [review notes](docs/review.md)
for current limitations. Report vulnerabilities privately as described in
the [security policy](SECURITY.md).
