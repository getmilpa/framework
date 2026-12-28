## Summary

<!-- Describe what this PR changes and why in 1–3 sentences. -->

## Contribution type

- [ ] Documentation or typo fix (no prior issue approval required)
- [ ] Added failing-test reproducer only under `tests/*Test.php` (links an open bug issue; no prior approval required)
- [ ] Code change linked to a maintainer-accepted issue (`bug:accepted` or `feature:adr`)

## Linked issue

<!-- Required for external code PRs and test-only reproducers. Example: Closes #<number> -->
Closes #

## Milpa area touched

- [ ] `area:core-runtime`
- [ ] `area:http-security`
- [ ] `area:data-domain`
- [ ] `area:ui-live`
- [ ] `area:agent-mcp`
- [ ] `area:dx-onboarding`
- [ ] `area:ci-governance`

## Deterministic verification checklist

- [ ] `php bin/coa plugins:list --json` exits `0`
- [ ] `vendor/bin/phpunit` passes (including a failing-before / passing-after test for behavior changes)
- [ ] `vendor/bin/phpstan analyse` passes with zero errors
- [ ] `vendor/bin/php-cs-fixer fix --dry-run --diff` passes with zero diffs
- [ ] Commit messages follow Conventional Commits in English with no generator/AI attribution trailers
