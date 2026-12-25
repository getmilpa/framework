#!/usr/bin/env bash
# Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency
# enabled-house.sh — the suite in a house that ENABLED its capabilities, beside the rest of the boot proof.
#
#   scripts/ci/enabled-house.sh start      # run it in the background
#   scripts/ci/enabled-house.sh created    # wait until it no longer reads this checkout
#   scripts/ci/enabled-house.sh finish     # wait for it, print its log and exit with its result
#
# ── WHY THIS HOUSE EXISTS (greenhouse decisions/0552) ───────────────────────────────────────────
#
# Every other step installs the opt-ins with Composer alone, so config/ never declares them; a person runs
# `capabilities:enable`, which writes config/operations.php and config/plugins.php. That house failed three
# assertions pinned to the fresh state while CI stayed green. The suite asserts what the house declares, and
# this keeps both houses in CI.
#
# ── WHY IT RUNS BESIDE THE OTHERS ───────────────────────────────────────────────────────────────
#
# It takes half of the job and shares nothing with the other half except the checkout both are created from.
# So it keeps its own Composer cache, temporary directory and GnuPG home, and the step that changes the
# checkout waits for `created`. `finish` decides the result: a lane that failed, died or never ended is red.
set -euo pipefail

lane="${RUNNER_TEMP:?}/enabled-house"

ended() { [ -f "$lane/exit" ] || ! kill -0 "$(cat "$lane/pid")" 2>/dev/null; }
created() { [ -f "$lane/created" ] || ended; }
wait_for() {
  local limit=$((SECONDS + 900))
  until "$1"; do
    [ "$SECONDS" -lt "$limit" ] || { echo "::error::the enabled house is not $1 after 900 seconds"; tail -n 50 "$lane/log"; exit 1; }
    sleep 0.2
  done
}

case "${1:-}" in
  start)
    mkdir "$lane" "$lane/tmp"
    mkdir -m 700 "$lane/gnupg"
    cache=$(composer config --global cache-dir)
    [ ! -d "$cache" ] || cp -R "$cache" "$lane/composer-cache"
    COMPOSER_CACHE_DIR="$lane/composer-cache" TMPDIR="$lane/tmp" GNUPGHOME="$lane/gnupg" \
      nohup bash "$0" run > "$lane/log" 2>&1 < /dev/null &
    echo $! > "$lane/pid"
    ;;

  run)
    trap 'echo $? > "$lane/exit.part"; mv "$lane/exit.part" "$lane/exit"' EXIT
    # The key is a throwaway: enable is a lasting change and does not run unsigned.
    gpg --batch --pinentry-mode loopback --passphrase '' --quick-gen-key 'CI house <ci@milpa.invalid>' ed25519 sign never
    repository=$(php -r 'echo json_encode(["type" => "path", "url" => getcwd(), "options" => ["symlink" => false, "versions" => ["milpa/framework" => "dev-smoke"]]]);')
    composer create-project --repository="$repository" --no-interaction --no-progress --remove-vcs \
      milpa/framework "$lane/app" dev-smoke
    touch "$lane/created"
    rm -rf "$lane/app/.git"
    cd "$lane/app"
    for capability in milpa/agent milpa/ai-gateway milpa/auth milpa/data milpa/devtools milpa/mcp-server; do
      php bin/coa capabilities:enable "$capability" --sign
    done
    # The control: the enable really declared what the suite now reads, or this lane proves nothing. It asks the
    # loaded configuration, because the comments of a fresh config/operations.php already name DevToolsOperations.
    php -r '
      require "vendor/autoload.php";
      $missing = array_keys(array_filter([
          "the operations of milpa/devtools in config/operations.php" => !App\Tests\Support\OptIn::declaresOperationsOf("milpa/devtools", getcwd()),
          "PasskeyPlugin in config/plugins.php" => !in_array(Milpa\AppRuntime\Web\PasskeyPlugin::class, require "config/plugins.php", true),
      ]));
      if ($missing !== []) {
          echo "::error::capabilities:enable did not declare ", implode(" nor ", $missing), "\n";
          exit(1);
      }'
    vendor/bin/phpunit --fail-on-phpunit-warning
    # And the same analysis as the fresh house: enabling writes two files that the skeleton's config reads too.
    vendor/bin/phpstan analyse --no-progress --memory-limit=1G
    ;;

  created)
    wait_for created
    ;;

  finish)
    wait_for ended
    cat "$lane/log"
    result=$(cat "$lane/exit" 2>/dev/null) || { echo "::error::the enabled house died without a result"; exit 1; }
    [ "$result" = 0 ] || { echo "::error::the enabled house failed (exit $result)"; exit 1; }
    ;;

  *)
    echo "usage: scripts/ci/enabled-house.sh start|created|finish" >&2
    exit 2
    ;;
esac
