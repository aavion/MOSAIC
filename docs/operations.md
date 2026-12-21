# Operate MOSAIC on one Linux host

Serve only `public/` over HTTPS. Route application requests to
`public/index.php` and forward the Authorization header. Give PHP and
the console the same application account and environment. Use a local
filesystem that supports locks and atomic renames. No database, worker
or scheduled job is required.

## Install a release

Use PHP 8.4.1 or later with LDAP and Sodium, and Composer 2. Install
the versions in `composer.lock` from the release directory. Set
`APP_ENV=prod` and `APP_DEBUG=0` for both deployment and web requests.
Supply a separate random `APP_SECRET` through the process environment.
Set the [public origin](configuration.md#public-origin) in `DEFAULT_URI`
or use the YAML fallback `settings.public_url`. Choose an
[update channel](configuration.md#release-notifications) explicitly
if this installation should follow a channel other than `dev`.

```sh
export APP_ENV=prod APP_DEBUG=0
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
composer check-platform-reqs --no-dev
```

Keep code, dependencies and `config/` read-only for web requests.
Allow the application account to write `var/`, including `var/cache/`
and `var/share/`. Restrict access to this tree. When using the vault,
keep `var/data/` and its subdirectories at `0700` and files at `0600`.
Use a real directory owned by the application account. The vault rejects
symlinks and hard-linked records.

Set `MOSAIC_CONFIG=mosaic.local.yaml` and configure a
[local account](configuration.md#create-a-local-profile) or
[external login](authentication.md#set-up-the-gateway). For OAuth or
personal upstream tokens, provision [vault keys](storage.md#configure)
before validation. Keep the keys in a separate secret store.

## Project version

The footer, MCP and OpenAPI read the project version from `composer.json`.
Before a merge that changes the version, edit `version` manually. Refresh
the lock file and validate both files together.

```sh
composer update --lock --no-install --no-scripts
composer validate --strict --no-check-version
```

Review the lock file diff and commit both files together. Use a new numeric
version for every build. The development suffix in Composer is independent
of the channels that receive the build.

### Publish a release

Publish one record per build in Flex. Select all approved channels on
that record. Include only changes since the preceding build in each
Markdown changelog. Keep older records so the service can combine the
changes for users who skip releases. The notes are public.

The [status page](configuration.md#release-notifications) requests
`GET /versions.json?check=MOSAIC__v{version}` for stable releases and reads
`latest.stable`. Other channels append `-{channel}` to the numeric version.
For example, a check for `MOSAIC__v0.1.3-dev` can return this schema 1
response.

```json
{
  "schema": 1,
  "projects": {
    "dbce7bc7024007af8beb11b5f7f2a4d7": {
      "project": "MOSAIC",
      "active": true,
      "latest": {
        "dev": {
          "version": "0.1.5",
          "from_version": "0.1.4",
          "changelog": "### 0.1.5\n\n- Added `ask`.\n\n### 0.1.4\n\n- Added OAuth sign-in.",
          "download": "https://www.aavion.dev/mosaic/download"
        }
      }
    }
  }
}
```

The service supplies one changelog under `latest.<channel>`, newest
release first. MOSAIC compares the target version with the installed
version. The optional HTTPS download link can come from the project
if the release omits it.

Return HTTP 200 with `{"schema":1,"projects":{}}` when no update applies.
For an unknown or unpublished channel, return HTTP 404 with
`{"schema":1,"projects":{},"error":"unknown_or_unpublished_channel"}`.
MOSAIC also accepts the earlier `unknown_channel` code in the same response.
These empty results use the normal refresh interval. All other HTTP 404
responses count as failed checks.

## Upgrade from an earlier development build

If you use `settings.public_url`, remove the old `DEFAULT_URI=http://localhost`
default from any retained environment files or server settings. A nonempty
`DEFAULT_URI` now overrides the YAML origin. Rebuild any compiled environment
file after the change.

Keep `composer.json` with the deployed application. Install from the new
lock file and rebuild the production cache in the new release directory.
Existing YAML and encrypted records need no conversion.

If you enabled `ask`, review the [assistant limits](assistant.md#limits-and-model-contract).
It now sends the full eligible catalog by default. Set `max_candidates: 32`
to retain the previous local selection.

## Verify the deployment

Run both commands from the release directory as the application account.

```sh
php bin/console mosaic:validate
php bin/console mosaic:doctor
```

`mosaic:validate` reports invalid YAML, references and local OpenAPI
documents. Review any skipped operations. `mosaic:doctor` checks the same
configuration, reads back a temporary cache entry and tests lock exclusion.
With `MOSAIC_VAULT_KEYS` set it also writes and consumes a temporary
encrypted record. The vault check is skipped when keys are absent.
A failed check returns a nonzero exit code. Neither command contacts an
upstream or verifies previously saved credentials.

Check `GET /readyz` for HTTP 200. Then fetch `/openapi.json` with a
test account and check for an expected tool. The default empty configuration
can pass readiness. If the catalog differs from the CLI result, check the
environment passed to PHP by the web server.

## Publish configuration through Semaphore

Run one Ansible deployment at a time. Render Jinja templates on the
deployment side. Use environment references for secrets and
[protect sensitive task output](https://docs.ansible.com/projects/ansible/latest/reference_appendices/logging.html#protecting-sensitive-data-with-no-log)
with `no_log: true`. Avoid debug output for these tasks.

1. Write changed includes, local specifications and context files under a
   fresh directory such as `config/mosaic/release-2/`. Keep the old files
   intact. Render a complete candidate at `config/mosaic/candidate.yaml`.
   Every reference uses a path relative to `config/`, such as
   `file: mosaic/release-2/weather.yaml`.
2. Run the following checks under the application account. Stop on failure.

   ```sh
   MOSAIC_CONFIG=mosaic/candidate.yaml php bin/console mosaic:validate
   MOSAIC_CONFIG=mosaic/candidate.yaml php bin/console mosaic:doctor
   ```

3. Save a private copy of the active root YAML. As the deployment account,
   publish the candidate with one rename on the same filesystem.

   ```sh
   mv -- config/mosaic/candidate.yaml config/mosaic.local.yaml
   ```

4. Repeat the HTTP checks. Requests pick up the new root on the next load.
   Keep the previous includes for in-flight requests and rollback. To roll
   back, check the previous policy is still safe and publish its root the
   same way. Leave the Symfony cache in place for YAML changes.

## Switch code releases

Build the new release in a separate directory and validate its configuration.
Drain requests and stop console writes. If the gateway uses a vault, back up
the live `var/data/` before moving it to the new release on the same
filesystem. The destination must be absent. Run the first vault check in
the new release after the move, since `mosaic:doctor` can create an empty
vault. Verify the records as described below.

Switch the web root to the new `public/` directory, restart PHP and
repeat the HTTP checks. Allow one active writer. To roll back, first
confirm the previous release supports the current data format. Stop traffic
and move the current vault back before switching the web root.

## Back up and restore

Pause web requests and console writes. Back up the entire `var/data/`
tree including `current/` and `next/`. Keep a protected copy of the
matching configuration and release identifier. Back up the full key ring
separately. Keep prior keys while any backup still depends on them.
Cache directories are disposable.

Restore into a clean release with traffic stopped. Restore the directory,
ownership and modes, then supply the matching keys and configuration.
Verify that the expected records are present before running the checks.
An empty vault also passes verification.

```sh
php bin/console mosaic:doctor
php bin/console mosaic:vault:rotate
```

The [rotation command](storage.md#rotate-keys) checks every record and
re-encrypts records from older keys with the first key. If verification
fails, keep traffic stopped and check the matching backup and keys.
A missing key cannot be reconstructed from the backup.

A restore can bring back revoked credentials or grants. Resolve any
revocations before reopening access. In an isolated recovery test, use
the owner's `user` action `credentials` to check the stored flag and
verify the credential with a read-only test service. Never print tokens.
