# PHP quality checks

Run these commands from the project root with development packages installed.

```sh
composer install
composer quality
php bin/phpunit
```

[GitHub Actions](../.github/workflows/checks.yaml) runs the same checks on
PHP 8.4, 8.5 and 8.6. Both tools inspect `src/` and `tests/` without
rewriting files. Run either command separately to investigate a failure.

- `vendor/bin/phpstan analyse` uses [level 5](../phpstan.dist.neon) and the
  PHP version from `config.platform.php` in [composer.json](../composer.json).
  It checks argument types, method calls and control flow. Fix the contract
  or code that caused a finding. The project has no error baseline.
- `vendor/bin/phpcs -s` prints the rule identifier for each formatting issue.
  The [project rules](../phpcs.xml.dist) use PSR-12 with short arrays and
  flexible line lengths. They allow compact operator spacing, multiline
  conditions and grouped arguments in calls.

PHPStan (MIT) and PHP_CodeSniffer (BSD-3-Clause) are development dependencies.
Neither adds a transitive package to the lock file. Production installations
using `composer install --no-dev` omit both tools.

## Local 0.2.0 verification

On 2026-12-21, PHP 8.4.29, 8.5.14 and 8.6.1 each passed 652 tests
with 3,230 assertions, static analysis, formatting and the Symfony checks.
The 8.4 and 8.5 runs used separate source copies and fresh Composer
installations. The [production archive](operations.md#build-a-production-archive)
passed extraction and vault checks under 8.4 and 8.6. The GitHub-hosted
workflow still needs to run on the committed revision.

## Dependency review

On 2026-12-21, Composer 2.9.5 reported no matching security advisories
or abandoned packages in [composer.lock](../composer.lock). This check
covers the published metadata available on that date.

| Scope | Direct | Transitive | MIT | BSD-3-Clause | Apache-2.0 |
| --- | ---: | ---: | ---: | ---: | ---: |
| Production | 24 | 52 | 66 | 6 | 4 |
| Development only | 5 | 26 | 6 | 25 | 0 |

The table counts each package once. Composer also lists GPL options for
`nette/schema` and `nette/utils`. Both packages offer a
[BSD alternative](https://nette.org/en/license), counted above. Preserve
license files and copyright notices in release archives, including the
`NOTICE` files in `opis/json-schema` and `opis/string`.

Composer found no newer releases for the 76 production packages on the
configured PHP platform. Check the support horizon for
[`defuse/php-encryption` 2.4.0](https://github.com/defuse/php-encryption#php-encryption)
before release. Its README promises support through at least 2024-01-01.
Both MOSAIC and `league/oauth2-server` require this package.

Twenty development packages had newer releases. Nineteen involve major
versions in the PHPUnit dependency tree. Review the migration before
[PHPUnit 12.5 bugfix support ends](https://phpunit.de/supported-versions.html)
on 2027-02-05. The remaining update is `staabm/side-effects-detector`
from 1.0.5 to 1.0.6. This review left the installed versions unchanged.

Repeat the review after dependency changes and before publication.
The audit and version comparison need network access.

```sh
composer audit --locked --abandoned=fail
composer outdated --no-plugins --locked --all
composer licenses --locked --format=summary
composer licenses --locked --no-dev --format=summary
composer why --locked defuse/php-encryption
```
