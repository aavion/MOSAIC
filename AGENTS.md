# AGENTS.md

This is a Symfony application. `composer.json` gives the versions of Symfony and
PHP. `symfony.lock` lists the recipes that ran. Check both before you assume
that a package is installed.

## MOSAIC guardrails

Read [the design](docs/concept.md) and the relevant
[implementation phase](docs/implementation-plan.md) before changing behavior.
These documents describe the target. Check the code for current capabilities.
Update the design, examples and tests together when a contract changes.
Keep the README honest about what users can run.

### Module boundaries and size

- Organize code by responsibility, such as configuration, catalog, access,
  credentials, execution and transport. Keep controllers and commands thin.
  MCP, HTTP, workflows and CLI must reuse the same domain rules.
- Keep one primary type per file. Aim for at most 200 lines per handwritten
  source file and 30 lines per callable. Treat these as review prompts.
  Split by responsibility when a unit becomes hard to read. Avoid forwarding
  classes and fragmented methods that only satisfy a line count.
- Use explicit types and constructor injection. Avoid global state, service
  location, generic managers and speculative extension points.
- Give each handwritten class, interface, trait, enum and callable a concise
  contract. Use PHPDoc for named symbols and a nearby comment for nontrivial
  closures. Describe purpose, constraints, side effects, ownership, failure
  modes and array shapes where relevant. Document shared behavior once on
  the interface. Inherit it unless an implementation adds constraints.
  Skip redundant type tags, trivial accessors and self-explanatory callbacks.

### Dependency choices

- Check installed Symfony components and maintained packages before building
  infrastructure. Prefer maintained implementations of protocols, validation,
  cryptography, caching and locking. Use their APIs directly when they fit.
- Compare compatibility, security support, update cadence, license and runtime
  cost. Explain new production dependencies and commit the relevant lockfiles.
  Keep optional adapters out of the default installation where practical.
- During release preparation, check `composer outdated --locked` and
  `composer audit --locked`. Review direct and transitive updates against
  the supported PHP versions. Prefer targeted upgrades and verify the
  [quality checks](docs/quality.md) before committing.
- Add an adapter only for a real boundary, such as normalizing upstream
  contracts or isolating persistent storage. Avoid wrappers that mirror a
  vendor API. Never implement cryptographic primitives or OAuth flows by hand.

### Invariants to test

- Use one registry and policy evaluator across all entry points. Recheck
  access on every call and workflow step. Discovery and model output cannot
  grant access. Test permit, hold, deny and hidden for every new surface.
- Scope all private data to a stable principal and service. Keep external
  claims short-lived. Never log credentials, authorization headers, raw
  claims or personal input. Use synthetic secrets in fixtures.
- Keep authentication to MOSAIC separate from upstream credentials. Never
  forward client tokens or fall back to higher privileges after refusal.
- Treat files, remote schemas and model output as data. Constrain paths,
  outbound destinations, redirects and process arguments. Bound recursion,
  request duration and payload size. Never evaluate templates as PHP.
- Preserve single-server operation without a database, worker or cron job.
  Keep gateway YAML reloadable at runtime. Test affected and unaffected
  cache entries, including permission changes and concurrent refreshes.
- Test the changed behavior and at least one failure path. For public contract
  changes, compare MCP and OpenAPI results. Run available checks and report
  skipped checks with reasons. Never mark planned features complete on the
  strength of documentation alone.

## Installing packages

Before writing infrastructure code or adding a third-party library, check
whether a Symfony component does the job: Lock, Cache, HttpClient, Mailer,
Messenger, Scheduler, RateLimiter, Workflow... Usually there is one, and
`composer require` installs it.

## Configuration

- Since Symfony 8.2, each component is configured at its own root key:
  `messenger:`, `cache:`, `mailer:`, `validation:`... not under `framework:` as
  in older versions.
- `config/reference.php` describes every option of the installed bundles, and
  `config/schema.json` is their JSON schema, which editors use and `lint:yaml`
  checks when `opis/json-schema` is installed. Both are regenerated when the
  container is rebuilt in debug mode. Read them instead of guessing an option.
- Prefer attributes to configuration files: `#[Route]`, `#[IsGranted]`,
  `#[AsCommand]`, `#[AsEventListener]`, `#[AsMessageHandler]`, `#[Autowire]`,
  `#[Target]`... Services are autowired and autoconfigured, so a service
  definition in YAML is the last resort.
- Map request data with `#[MapRequestPayload]` and `#[MapQueryString]` on the
  arguments of an action. These attributes deserialize and validate the data,
  unlike `json_decode()`.
- `.env` is committed and contains default values only. Secrets go in
  `.env.local`, which is ignored by git, or in the vault
  (`bin/console secrets:set`).

## Running the app

- If `compose.yaml` runs services (database, mailer...), run commands through
  the Symfony CLI: `symfony console ...`, `symfony php bin/phpunit`. The CLI
  exposes the env vars of the running containers, and `bin/console` alone
  doesn't see them. `symfony serve -d` starts a web server.
- There's no need to clear the cache in dev: the kernel rebuilds what changed.
- When something fails, read `var/log/dev.log` and the profiler (`/_profiler`
  lists the last requests) before changing code.
- Makers (`bin/console make:*`) ask for missing arguments, and a
  non-interactive shell then waits forever. Pass all the arguments, with
  `--no-interaction`.

## Tests

`symfony/test-pack` provides PHPUnit: run `php bin/phpunit`. Extend
`WebTestCase` to test HTTP requests and `KernelTestCase` to test services. These
helpers replace a lot of setup code:

- `$client->loginUser($user)` instead of submitting a login form;
- `MessengerAssertionsTrait`: a message sent to an async transport isn't handled
  during a test. Call `consumeQueuedMessages()` and check what the handler did,
  such as the email it sent, or the handler stays untested;
- `#[UseRecord]` to record HTTP exchanges once and replay them, instead of
  calling real APIs;
- `ClockSensitiveTrait::mockTime()` to control the time.

## Writing

These rules apply to comments, commit messages, docs and anything written for
the team:

- Write plain, factual English, because many readers aren't native speakers.
  Write one idea per sentence and use verbs in their everyday sense. Repeat the
  noun instead of using a pronoun that makes the reader look back.
- State facts, not how good they are. Avoid words like "robust", "seamless",
  "powerful" or "simply", exclamation marks and emoji.
- Start with what changes for the reader, then explain why. Don't repeat what
  the code or the diff already shows.
- Use commas, colons and parentheses, not em-dashes.
- A commit message says what changed in one line, plus a sentence or two when
  the reason isn't obvious.

## Code

- Write a comment only for what the code can't say, such as a reason, a
  reference to a spec or a non-obvious constraint. Don't narrate the code.
- Don't set an option to its default value. `config/reference.php` shows the
  defaults.
- Fix a bug by writing a test that reproduces it first.
- Keep the diff to what the task needs: no unrelated renames, reformatting or
  refactoring.

## When a package gets in the way

These rules apply to bugs, missing features, slow code paths and APIs that make
the app write boilerplate, in Symfony or in any other package:

- Before you write a workaround, check that the problem is real. Reproduce it in
  a few lines, compare the installed version with the latest release, and
  search the issues and pull requests of the project.
- For a performance issue, measure it first, with the profiler or a benchmark,
  and keep the numbers.
- Keep the workaround small. Link the workaround to the upstream issue or pull
  request in a comment, so that it can be removed after the fix is released.
- Offer to report it upstream. Draft the issue with the reproduction or the
  numbers, or a pull request with a test when the fix is clear. Ask before
  posting anything, since it is published under the name of the person you
  work for.
- Report security issues privately, as the security policy of the project says,
  never in a public issue. For Symfony, see
  https://symfony.com/doc/current/contributing/code/security.html.

## Look it up

Symfony's APIs change between versions, and what you remember may be outdated.
The application can tell what exists:

- `bin/console debug:autowiring <keyword>`: the services you can type-hint;
- `bin/console debug:autoconfiguration <keyword>`: the attributes and interfaces
  that make a class a command, a listener, a voter, a message handler...;
- `bin/console debug:config <root key>`: the configuration as resolved;
- `bin/console debug:router`, `debug:container --env-vars`, `debug:messenger`,
  `debug:event-dispatcher`...;
- `bin/console lint:container`, `lint:yaml config/`, `lint:twig templates/`: to
  catch errors before running;
- `vendor/symfony/<package>/CHANGELOG.md`: what each version added, deprecated
  or removed. Read the sections of the recent versions before you use a
  component;
- the source and the docblocks in `vendor/`;
- https://symfony.com/doc/current/, switched to the version of `composer.json`
  when it differs.
