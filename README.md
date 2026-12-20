# MOSAIC

**MCP Orchestration Server for APIs, Integrations and Connections**

One gateway for many services. Five tools for your client.

[Design](docs/concept.md) · [Implementation plan](docs/implementation-plan.md) · [Security](SECURITY.md)

> [!NOTE]
> MOSAIC is in the design phase. This repository contains the Symfony skeleton.
> The API and examples below describe the planned behavior.

## Find a tool without loading the entire catalog

Imagine connecting an assistant to a Git service, a file server and an internal
API. Together they expose thousands of operations. MOSAIC keeps the client's
initial tool list small. The assistant looks up only the contracts it needs.

| Tool | What the client can do |
| --- | --- |
| `status` | Check identity and service availability |
| `list` | Browse services or search their tools |
| `help` | Read instructions or inspect an operation's schema |
| `call` | Run an operation with validated arguments |
| `user` | Review activity and manage personal credentials |

For example, to open an issue the assistant would send three requests.

```text
list  {"search":"create issue"}
help  {"tool":"gh_create_issue"}
call  {"tool":"gh_create_issue","arguments":{"repository":"aavion/mosaic","title":"Document local setup"}}
```

The `gh` prefix identifies the connection. An optional sixth tool, `ask`,
can suggest an operation or explain why access is restricted.

## How it fits together

```mermaid
flowchart LR
    MCP[MCP client] --> Gateway[MOSAIC]
    API[OpenAPI client] --> Gateway
    YAML[YAML configuration] --> Gateway
    Gateway --> Tools[MCP servers]
    Gateway --> HTTP[HTTP APIs]
    Gateway --> Identity[Identity provider]
```

- **Configure with files.** Render YAML with Ansible or maintain it by hand.
  Discover upstream tools, select operations and compose workflows.
- **Control access.** Apply group rules to services and tools. Keep personal
  credentials separate for each user and connection.
- **Run on one web server.** Refresh catalogs on demand and store persistent
  data locally. The default installation needs no database or background worker.

## Explore the skeleton

The project targets PHP 8.4 or later and Symfony 8.2. With Composer installed,
run these commands from the repository root to inspect the current application.

```sh
composer install
php bin/console about
```

See the [implementation plan](docs/implementation-plan.md) for milestones and
acceptance checks. Report vulnerabilities privately as described in the
[security policy](SECURITY.md).
