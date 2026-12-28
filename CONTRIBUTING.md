# Contributing to Milpa Framework

Thanks for your interest in contributing! `milpa/framework` is both the **starting-point template**
for a Milpa app (`composer create-project milpa/framework myapp`) and the **single public intake
door** for bug reports and proposals across the Milpa ecosystem.

It is deliberately tiny: a `Milpa\Runtime\Kernel::boot()` call, one plugin, one route, one page,
and a minimal `coa` CLI, with **zero database** and nothing to configure before it runs. Every
change has to keep the generated starting point **booting and serving on the first try**.

## Issue-first workflow

Milpa makes acceptance criteria executable before human review:

1. **Bug reports** must use the
   [Bug report form](https://github.com/getmilpa/framework/issues/new?template=bug_report.yml) with
   a minimal clean-install reproducer (`composer create-project milpa/framework ...`) and exact
   failing output. Reports without a runnable reproducer are labeled `needs-repro` and
   automatically close after 14 days of inactivity.
2. **Feature & architecture proposals** must use the
   [Feature proposal form](https://github.com/getmilpa/framework/issues/new?template=feature_proposal.yml),
   stating the real pain in a Milpa house, which of the 7 Milpa areas it touches, and why it cannot
   live as an external plugin or opt-in package.
3. **Maintainer triage outcomes (4 labels):**
   - `bug:accepted` — reproduced on a clean install and converted into a failing test; ready for a fix PR.
   - `feature:plugin` — valuable capability that belongs in an external plugin or opt-in package rather than core.
   - `feature:adr` — accepted for core design; requires an ADR before code implementation.
   - `wontfix` — conflicts with an existing ADR or architectural principle (closed with a reference to the governing decision).

## External pull requests

External PRs are welcome under a clear, automated **Issue-first** rule enforced by
`.github/workflows/pr-admission-gate.yml`:

- **Open directly without prior approval:**
  - Documentation and typo fixes (`*.md`, `LICENSE`, `NOTICE`, excluding governance, security, release, and agent-instruction docs).
  - Added test-only PRs under `tests/*Test.php` that add a minimal failing test reproducing an **open** bug issue (linked in the PR body, e.g. `Refs #<number>`).
- **Requires prior issue approval (`bug:accepted` or `feature:adr`):**
  - Any PR that modifies application, runtime, configuration, recipe, existing test suites, or
    workflow code must link an open maintainer-accepted issue (`Closes #<number>`) in the PR
    description. Unsolicited code PRs fail the admission check automatically without consuming
    maintainer review bandwidth.
- **Green gates before human review:**
  - Maintainers only review PRs after all deterministic area gates pass (`php -l`, boot proof,
    live HTTP `200`, PHPUnit, PHPStan, `php-cs-fixer`, and workflow security pins).
- **Fail-closed security on fork PRs:**
  - All pull request workflows run under `pull_request` with least-privilege read-only tokens and
    zero secrets (never `pull_request_target` on fork code). Maintainers may adopt a contributor's
    reproducer test (with credit) and author a clean fix directly when that is faster and safer.

## Getting started

```bash
composer install
php bin/coa plugins:list --json   # boots the real kernel; must exit 0
php -S 127.0.0.1:8000 -t public public/router.php   # then: curl -s -o /dev/null -w '%{http_code}' http://localhost:8000/  → 200
vendor/bin/phpunit                # the boot and contract tests
vendor/bin/php-cs-fixer fix --dry-run --diff
vendor/bin/phpstan analyse
```

CI runs the boot proof end to end on PHP 8.3 and 8.4 — `composer install`, a `php -l` syntax
pass, code style, `php bin/coa plugins:list --json` exiting 0, a live `php -S` + `curl /`
returning **200**, PHPStan, and PHPUnit. Run the commands above locally before opening a PR.

> The `composer.json` declares `path` repositories for the sibling `milpa/*` packages so the
> template can be developed inside the framework workspace. Once published, those packages resolve
> from Packagist and the path entries are simply ignored — you do not need sibling checkouts to
> work on this package against released dependencies.

## Guidelines

- **PHP >= 8.3**, with `declare(strict_types=1);` in every file.
- **Keep it minimal.** This package teaches the shape of a Milpa app; it is not the place to
  demonstrate every feature. New capabilities belong in a plugin or an example repo.
- **Keep it booting.** If a change touches `public/index.php`, `bin/coa`, `config/`, or
  `HelloPlugin`, prove the app still boots (`php bin/coa plugins:list --json`), serves `/` (200),
  and passes the boot test before pushing.
- **[Conventional Commits](https://www.conventionalcommits.org/)** — releases and the CHANGELOG
  are generated automatically from commit messages. Use `feat:` / `fix:` / `docs:` / `chore:`
  etc.; a change that alters the scaffold's public shape is a `feat!:` / `BREAKING CHANGE:`
  (bumps MINOR while the package is `0.x`, MAJOR once it reaches `1.0`).

## Code style

The whole Milpa family shares one coding standard, committed verbatim in every repo as
`.php-cs-fixer.dist.php` and enforced by CI. In short:

- **[PSR-12](https://www.php-fig.org/psr/psr-12/) base**: 4 spaces (never tabs); opening braces
  on the **next line** for classes and methods, on the **same line** for control structures; one
  statement per line.
- **Family deltas on top of PSR-12**: short array syntax (`[]`), one space around string
  concatenation (`$a . $b`), fully-multiline method arguments when split, no unused imports,
  aligned/separated/trimmed PHPDoc tags, trailing commas in multiline constructs.

Check and fix locally before pushing:

```bash
vendor/bin/php-cs-fixer fix --dry-run --diff   # what CI runs
vendor/bin/php-cs-fixer fix                    # apply
```

Do not tweak `.php-cs-fixer.dist.php` in one package alone — the standard changes in lockstep
across the family or not at all.

## License

By contributing, you agree that your contributions are licensed under the
[Apache License 2.0](LICENSE).

---

Milpa is developed and maintained by [TeamX Agency](https://teamx.agency).
