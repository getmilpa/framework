#!/usr/bin/env bash
# Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency
# release-smoke.sh — comprehensive pre-release smoke gate executed BEFORE every release.
#
# Replaces manual post-release smoke testing by proving the exact exported dist archive
# (`git archive HEAD`, with zero `.git` and zero maintainer files) end to end:
#   1. Base house: composer validate/install, stamp, PHPUnit (0 failures/skips/fixture noise),
#      PHPStan, php-cs-fixer, CLI operations, foundation:found --dry-run, serve --dry-run --json,
#      recipe:try -> sandbox:list -> sandbox:discard, live HTTP (/, HEAD /, Strict CSP, /welcome/*,
#      /design/*, 404 text/JSON, /design/nope.css 404), and headless Chrome/Chromium CDP on /.
#   2. MCP surface: capabilities:enable milpa/mcp-server --sign + real stdio JSON-RPC initialize
#      and tools/list.
#   3. All 5 shipped recipes (notes, web-forms-live, api-sql-auth, saas-multitenant, worker-jobs):
#      recipe:list honesty, recipe:plan --sign hints, recipe:apply --sign with clean remaining,
#      house PHPUnit + PHPStan + config/plugins.php php-cs-fixer + doctor --ci, live HTTP/SQL
#      outcomes, var/inquiries.json + CLI shared op, and headless Chrome/Chromium CDP on /contacts.
#   4. Optional sibling candidate overlay (`--candidate-package=milpa/foo --candidate-dir=/path`)
#      so pre-release-rc.yml runs this exact smoke before tagging sibling packages too.
#
# Exit codes: 0 = proven green, 1 = candidate broke an assertion, 2 = environment could not prove.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
FRAMEWORK_DIR="$(cd "$SCRIPT_DIR/../.." && pwd)"
CANDIDATE_PKG=""
CANDIDATE_DIR=""
CANDIDATE_VER=""

for arg in "$@"; do
  case "$arg" in
    --candidate-package=*) CANDIDATE_PKG="${arg#*=}" ;;
    --candidate-dir=*)     CANDIDATE_DIR="${arg#*=}" ;;
    --candidate-version=*) CANDIDATE_VER="${arg#*=}" ;;
    --framework-dir=*)     FRAMEWORK_DIR="${arg#*=}" ;;
    *) echo "::error::unknown argument: $arg" >&2; exit 2 ;;
  esac
done

CHROME="$(command -v google-chrome || command -v chromium || command -v chromium-browser || true)"
if [ -z "$CHROME" ]; then
  echo "::error::headless Chrome/Chromium not found; cannot prove browser console and CSP" >&2
  exit 2
fi
if ! command -v node >/dev/null 2>&1; then
  echo "::error::node not found; cannot drive Chromium CDP" >&2
  exit 2
fi
if ! node -e 'if (typeof WebSocket !== "function") process.exit(1);' 2>/dev/null; then
  echo "::error::node >= 22 with built-in WebSocket is required for CDP verification" >&2
  exit 2
fi
if ! command -v bwrap >/dev/null 2>&1 || ! bwrap --unshare-all --ro-bind / / -- true >/dev/null 2>&1; then
  echo "::error::bubblewrap (bwrap) cannot confine a trial on this host" >&2
  exit 2
fi

WORK="${RUNNER_TEMP:-${TMPDIR:-/tmp}}/milpa-release-smoke-$$"
SERVER_PID=""
CHROME_PID=""

stop_procs() {
  if [ -n "$CHROME_PID" ]; then
    kill "$CHROME_PID" 2>/dev/null || true
    wait "$CHROME_PID" 2>/dev/null || true
    CHROME_PID=""
  fi
  if [ -n "$SERVER_PID" ]; then
    kill "$SERVER_PID" 2>/dev/null || true
    wait "$SERVER_PID" 2>/dev/null || true
    SERVER_PID=""
  fi
}

cleanup() {
  stop_procs
  rm -rf "$WORK"
}
trap cleanup EXIT

mkdir -p "$WORK/tmp" "$WORK/base"
mkdir -m 700 "$WORK/gnupg"

cache=$(composer config --global cache-dir 2>/dev/null || true)
if [ -n "$cache" ] && [ -d "$cache" ]; then
  cp -R "$cache" "$WORK/composer-cache"
else
  mkdir -p "$WORK/composer-cache"
fi

export COMPOSER_CACHE_DIR="$WORK/composer-cache"
export TMPDIR="$WORK/tmp"
export GNUPGHOME="$WORK/gnupg"

gpg --batch --pinentry-mode loopback --passphrase '' --quick-gen-key 'Pre-release smoke <smoke@milpa.invalid>' ed25519 sign never >/dev/null 2>&1

pick_port() {
  php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); $n = stream_socket_get_name($s, false); fclose($s); echo substr($n, strrpos($n, ":") + 1);'
}

start_server() {
  local house="$1"
  local port="$2"
  local probe_path="${3:-/}"
  local log="$WORK/php-server-${port}.log"
  stop_procs
  (cd "$house" && exec php -S "127.0.0.1:${port}" -t public >"$log" 2>&1) &
  SERVER_PID=$!
  for _ in $(seq 1 40); do
    if curl -s -o /dev/null "http://127.0.0.1:${port}${probe_path}"; then
      return 0
    fi
    sleep 0.25
  done
  echo "::error::php -S failed to start for $house on port $port" >&2
  cat "$log" >&2 || true
  exit 1
}

run_cdp() {
  local mode="$1"
  local url="$2"
  local profile="$WORK/chrome-${mode}-$$"
  local cdp_port
  cdp_port="$(pick_port)"
  mkdir -p "$profile"
  "$CHROME" --headless=new --no-sandbox --disable-gpu --disable-dev-shm-usage \
    --no-first-run --no-default-browser-check --disable-background-networking \
    --disable-extensions --disable-sync --metrics-recording-only --mute-audio \
    --remote-debugging-address=127.0.0.1 \
    --user-data-dir="$profile" \
    --remote-debugging-port="$cdp_port" \
    about:blank >"$WORK/chrome-${mode}.log" 2>&1 &
  CHROME_PID=$!
  local rc=0
  node "$SCRIPT_DIR/smoke-cdp.mjs" "$mode" "$cdp_port" "$url" >"$WORK/cdp-${mode}.json" || rc=$?
  local chrome_alive="no"
  if kill -0 "$CHROME_PID" 2>/dev/null; then
    chrome_alive="yes"
  fi
  kill "$CHROME_PID" 2>/dev/null || true
  wait "$CHROME_PID" 2>/dev/null || true
  CHROME_PID=""
  if [ "$rc" -ne 0 ]; then
    echo "::error::Headless browser CDP check failed for mode=${mode} (chrome=${CHROME}, alive=${chrome_alive})" >&2
    cat "$WORK/cdp-${mode}.json" >&2 || true
    cat "$WORK/chrome-${mode}.log" >&2 || true
    exit 1
  fi
}

echo "=== 0. Export clean dist archive (git archive HEAD) ==="
git -C "$FRAMEWORK_DIR" archive --format=tar HEAD | tar -x -C "$WORK/base"
for absent in .git .github .githooks scripts CHANGELOG.md tools/boot-proof.sh tests/Framework/SkeletonDistributionTest.php; do
  if [ -e "$WORK/base/$absent" ]; then
    echo "::error::exported dist archive must not contain $absent" >&2
    exit 1
  fi
done

CANDIDATE_USED="milpa/framework (dist archive)"
if [ -n "$CANDIDATE_PKG" ]; then
  if [ -z "$CANDIDATE_DIR" ] || [ ! -d "$CANDIDATE_DIR" ]; then
    echo "::error::--candidate-dir is required when --candidate-package is set" >&2
    exit 2
  fi
  mkdir -p "$WORK/candidate-dist"
  git -C "$CANDIDATE_DIR" archive --format=tar HEAD | tar -x -C "$WORK/candidate-dist"
  if [ -z "$CANDIDATE_VER" ]; then
    CANDIDATE_VER=$(php -r '
      $m = json_decode((string) @file_get_contents($argv[1]), true);
      echo is_array($m) && is_string($m["."] ?? null) ? $m["."] : "";
    ' "$CANDIDATE_DIR/.github/.release-please-manifest.json")
  fi
  if [ -z "$CANDIDATE_VER" ]; then
    echo "::error::could not determine candidate version for $CANDIDATE_PKG" >&2
    exit 2
  fi
  CANDIDATE_USED="${CANDIDATE_PKG} ${CANDIDATE_VER} (dist archive overlay)"
  php -r '
    $file = $argv[1];
    $pkg = $argv[2];
    $ver = $argv[3];
    $dir = $argv[4];
    $json = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    $repos = $json["repositories"] ?? [];
    array_unshift($repos, [
      "type" => "path",
      "url" => $dir,
      "options" => ["symlink" => false, "versions" => [$pkg => $ver]],
    ]);
    $json["repositories"] = $repos;
    file_put_contents($file, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
  ' "$WORK/base/composer.json" "$CANDIDATE_PKG" "$CANDIDATE_VER" "$WORK/candidate-dist"
fi

(
  cd "$WORK/base"
  if [ -z "$CANDIDATE_PKG" ]; then
    composer validate --strict
  fi
  composer install --no-interaction --no-progress --prefer-dist >/dev/null
  php tools/stamp-framework.php
  php -r '
    $r = json_decode((string) file_get_contents(".milpa/framework.json"), true);
    if (!is_array($r) || !isset($r["born"]) || !is_string($r["version"] ?? null)) {
        fwrite(STDERR, "missing born stamp in .milpa/framework.json\n");
        exit(1);
    }
  '
  if [ -n "$CANDIDATE_PKG" ]; then
    php -r '
      $lock = json_decode((string) file_get_contents("composer.lock"), true);
      $pkg = $argv[1]; $ver = $argv[2];
      foreach (array_merge($lock["packages"] ?? [], $lock["packages-dev"] ?? []) as $p) {
          if (($p["name"] ?? "") === $pkg) {
              $got = ltrim((string) ($p["version"] ?? ""), "v");
              $type = $p["dist"]["type"] ?? "";
              if ($got !== $ver || $type !== "path") {
                  fwrite(STDERR, "candidate $pkg expected $ver (path), got $got ($type)\n");
                  exit(2);
              }
              echo "CANDIDATE_VERIFIED_IN_BASE=$pkg@$got\n";
              file_put_contents($argv[3], "$pkg@$got (base)\n", FILE_APPEND);
              exit(0);
          }
      }
      echo "CANDIDATE_CAPABILITY_PENDING=$pkg@$ver\n";
    ' "$CANDIDATE_PKG" "$CANDIDATE_VER" "$WORK/candidate-exercised"
  fi
)

FRAMEWORK_VER=$(php -r '$r=json_decode((string)file_get_contents($argv[1]),true); echo $r["version"] ?? "unknown";' "$WORK/base/.milpa/framework.json")

echo "=== 1. Base house smoke (PHPUnit, PHPStan, CS-Fixer, CLI, HTTP, Chromium /) ==="
(
  cd "$WORK/base"
  vendor/bin/phpunit --fail-on-warning --fail-on-phpunit-warning < /dev/null | tee "$WORK/base-phpunit.txt"
  if grep -Fq "born from framework 9.9.9" "$WORK/base-phpunit.txt"; then
    echo "::error::PHPUnit leaked fixture stdout into test output" >&2
    exit 1
  fi
  vendor/bin/phpstan analyse --no-progress --memory-limit=1G
  PHP_CS_FIXER_IGNORE_ENV=1 vendor/bin/php-cs-fixer fix --dry-run --diff

  php bin/coa list --json >"$WORK/coa-list.json"
  php -r '
    $d = json_decode((string) file_get_contents($argv[1]), true);
    if (!is_array($d) || ($d["ok"] ?? false) !== true) {
        fwrite(STDERR, "coa list --json failed\n");
        exit(1);
    }
    $count = count($d["read"] ?? []) + count($d["change"] ?? []);
    if ($count < 50) {
        fwrite(STDERR, "too few coa operations listed: $count\n");
        exit(1);
    }
    file_put_contents($argv[2], (string) $count);
  ' "$WORK/coa-list.json" "$WORK/ops-count.txt"

  php bin/coa foundation:found --domain="Smoke" --objective="Verify pre-release" --dry-run --json >"$WORK/found-dry.json"
  if grep -Fq "vendor/composer/../.." "$WORK/found-dry.json"; then
    echo "::error::foundation:found --dry-run printed unnormalized vendor/composer/../.. path" >&2
    cat "$WORK/found-dry.json" >&2
    exit 1
  fi

  php bin/coa serve --dry-run --json >"$WORK/serve-dry.json"
  php -r '
    $d = json_decode((string) file_get_contents($argv[1]), true);
    if (!is_array($d) || ($d["ok"] ?? false) !== true) {
        fwrite(STDERR, "serve --dry-run --json failed: " . file_get_contents($argv[1]) . "\n");
        exit(1);
    }
  ' "$WORK/serve-dry.json"

  php bin/coa recipe:try --recipe=notes --json >"$WORK/try-notes.json"
  trial_ws=$(php -r '
    $d = json_decode((string) file_get_contents($argv[1]), true);
    $r = $d["result"] ?? null;
    if (($d["ok"] ?? false) !== true || !is_array($r)) {
        fwrite(STDERR, "recipe:try failed: " . file_get_contents($argv[1]) . "\n");
        exit(1);
    }
    $digest = $r["planDigest"] ?? $r["plan_digest"] ?? null;
    if (!is_string($digest) || !preg_match("/^sha256:[0-9a-f]{64}$/", $digest)) {
        fwrite(STDERR, "recipe:try returned missing/invalid planDigest: " . file_get_contents($argv[1]) . "\n");
        exit(1);
    }
    $ws = $r["workspace"] ?? $r["id"] ?? "";
    if (!is_string($ws) || $ws === "") {
        fwrite(STDERR, "recipe:try returned missing workspace id\n");
        exit(1);
    }
    echo $ws;
  ' "$WORK/try-notes.json")

  php bin/coa sandbox:list --json >"$WORK/sandbox-list.json"
  grep -Fq "$trial_ws" "$WORK/sandbox-list.json" || {
    echo "::error::sandbox:list did not include recipe:try workspace $trial_ws" >&2
    cat "$WORK/sandbox-list.json" >&2
    exit 1
  }
  php bin/coa sandbox:discard --workspace="$trial_ws" --sign --json >/dev/null
)

port="$(pick_port)"
start_server "$WORK/base" "$port" "/"

# GET / headers & Strict CSP
status=$(curl -s -D "$WORK/home.hdr" -o "$WORK/home.body" -w '%{http_code}' "http://127.0.0.1:${port}/")
test "$status" = "200" || { echo "::error::GET / returned $status" >&2; exit 1; }
grep -qi '^content-security-policy:' "$WORK/home.hdr" || { echo "::error::missing CSP on GET /" >&2; exit 1; }
if grep -qi '^content-security-policy:.*unsafe-eval' "$WORK/home.hdr"; then
  echo "::error::CSP on GET / allows unsafe-eval" >&2
  exit 1
fi
grep -qi '^x-content-type-options:.*nosniff' "$WORK/home.hdr" || { echo "::error::missing nosniff on GET /" >&2; exit 1; }
grep -qi '^x-frame-options:' "$WORK/home.hdr" || { echo "::error::missing X-Frame-Options on GET /" >&2; exit 1; }
grep -qi '^permissions-policy:' "$WORK/home.hdr" || { echo "::error::missing Permissions-Policy on GET /" >&2; exit 1; }

# HEAD / -> 200 with 0 body bytes + Content-Length
read -r status head_size <<< "$(curl -s -I -o "$WORK/head.hdr" -w '%{http_code} %{size_download}' "http://127.0.0.1:${port}/")"
test "$status" = "200" || { echo "::error::HEAD / returned $status" >&2; exit 1; }
grep -qi '^content-length:' "$WORK/head.hdr" || { echo "::error::HEAD / missing Content-Length" >&2; exit 1; }
test "$head_size" -eq 0 || { echo "::error::HEAD / returned $head_size body bytes" >&2; exit 1; }

# 404 text + JSON + /design/nope.css
status=$(curl -s -o "$WORK/nope.txt" -w '%{http_code}' "http://127.0.0.1:${port}/nope")
test "$status" = "404" && test -s "$WORK/nope.txt" || { echo "::error::GET /nope failed ($status)" >&2; exit 1; }
status=$(curl -s -H 'Accept: application/json' -o "$WORK/nope.json" -w '%{http_code}' "http://127.0.0.1:${port}/nope")
test "$status" = "404" || { echo "::error::GET /nope JSON returned $status" >&2; exit 1; }
php -r '$d=json_decode((string)file_get_contents($argv[1]),true); if(($d["error"]??null)!=="not_found"||($d["status"]??null)!==404) exit(1);' "$WORK/nope.json"
status=$(curl -s -o "$WORK/design-nope.txt" -w '%{http_code}' "http://127.0.0.1:${port}/design/nope.css")
test "$status" = "404" && test -s "$WORK/design-nope.txt" || { echo "::error::GET /design/nope.css returned empty or non-404 ($status)" >&2; exit 1; }

# Headless browser CDP on Welcome page
run_cdp "welcome" "http://127.0.0.1:${port}/"
stop_procs
echo "PASS Phase 1: Base house (PHPUnit + PHPStan + CS-Fixer + CLI + HTTP + Chromium /)"

echo "=== 2. MCP stdio smoke ==="
cp -a "$WORK/base" "$WORK/house-mcp"
(
  cd "$WORK/house-mcp"
  php bin/coa capabilities:enable milpa/mcp-server --sign --json >"$WORK/mcp-enable.json"
  php -r '$d=json_decode((string)file_get_contents($argv[1]),true); if(($d["ok"]??false)!==true) exit(1);' "$WORK/mcp-enable.json"
  if [ "$CANDIDATE_PKG" = "milpa/mcp-server" ]; then
    php -r '
      $lock = json_decode((string) file_get_contents("composer.lock"), true);
      foreach ($lock["packages"] ?? [] as $p) {
        if ($p["name"] === "milpa/mcp-server" && ltrim($p["version"], "v") === $argv[1] && ($p["dist"]["type"] ?? "") === "path") {
          file_put_contents($argv[2], "milpa/mcp-server@" . $argv[1] . " (mcp)\n", FILE_APPEND);
          exit(0);
        }
      }
      fwrite(STDERR, "candidate milpa/mcp-server was not installed from path\n"); exit(2);
    ' "$CANDIDATE_VER" "$WORK/candidate-exercised"
  fi
  printf '%s\n%s\n%s\n' \
    '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2024-11-05","capabilities":{},"clientInfo":{"name":"smoke","version":"1.0"}}}' \
    '{"jsonrpc":"2.0","method":"notifications/initialized"}' \
    '{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}}' \
    | php bin/coa mcp >"$WORK/mcp-stdio.jsonl"
  php -r '
    $lines = array_values(array_filter(array_map("trim", file($argv[1]) ?: [])));
    $tools = null;
    foreach ($lines as $line) {
        $msg = json_decode($line, true);
        if (is_array($msg) && ($msg["id"] ?? null) === 2) {
            $tools = $msg["result"]["tools"] ?? null;
        }
    }
    if (!is_array($tools) || count($tools) < 50) {
        fwrite(STDERR, "MCP tools/list failed or returned < 50 tools: " . file_get_contents($argv[1]) . "\n");
        exit(1);
    }
    file_put_contents($argv[2], (string) count($tools));
    echo "PASS Phase 2: MCP stdio (" . count($tools) . " tools)\n";
  ' "$WORK/mcp-stdio.jsonl" "$WORK/mcp-tools-count.txt"
)

verify_candidate_in_lock() {
  local house="$1"
  if [ -z "$CANDIDATE_PKG" ]; then
    return 0
  fi
  (
    cd "$house"
    php -r '
      $lock = json_decode((string) file_get_contents("composer.lock"), true);
      $pkg = $argv[1]; $ver = $argv[2];
      foreach (array_merge($lock["packages"] ?? [], $lock["packages-dev"] ?? []) as $p) {
          if (($p["name"] ?? "") === $pkg) {
              $got = ltrim((string) ($p["version"] ?? ""), "v");
              $type = $p["dist"]["type"] ?? "";
              if ($got !== $ver || $type !== "path") {
                  fwrite(STDERR, "candidate $pkg expected $ver (path), got $got ($type)\n");
                  exit(2);
              }
              file_put_contents($argv[3], "$pkg@$got (" . basename($argv[4]) . ")\n", FILE_APPEND);
              exit(0);
          }
      }
    ' "$CANDIDATE_PKG" "$CANDIDATE_VER" "$WORK/candidate-exercised" "$house"
  )
}

apply_recipe() {
  local recipe="$1"
  local expected_kind="$2"
  local house="$WORK/house-${recipe}"

  cp -a "$WORK/base" "$house"
  (
    cd "$house"
    php bin/coa recipe:plan --recipe="$recipe" --json >"$WORK/${recipe}-plan.json"
    local digest
    digest=$(php -r '
      $d = json_decode((string) file_get_contents($argv[1]), true);
      $r = $d["result"] ?? null;
      if (($d["ok"] ?? false) !== true || !is_array($r)) {
          fwrite(STDERR, "recipe:plan failed: " . file_get_contents($argv[1]) . "\n");
          exit(1);
      }
      if (($r["kind"] ?? null) !== $argv[2]) {
          fwrite(STDERR, "expected kind " . $argv[2] . ", got " . var_export($r["kind"] ?? null, true) . "\n");
          exit(1);
      }
      $planText = json_encode($r);
      if (preg_match("/capabilities:enable\s+milpa\/[a-z0-9-]+(?!\s+--sign)/", $planText)) {
          fwrite(STDERR, "recipe:plan suggested capabilities:enable without --sign\n");
          exit(1);
      }
      $digest = $r["plan_digest"] ?? "";
      if (!is_string($digest) || !str_starts_with($digest, "sha256:")) {
          fwrite(STDERR, "invalid plan_digest: " . var_export($digest, true) . "\n");
          exit(1);
      }
      echo $digest;
    ' "$WORK/${recipe}-plan.json" "$expected_kind")

    if ! php bin/coa recipe:apply --recipe="$recipe" --plan="$digest" --sign --json >"$WORK/${recipe}-apply.json" 2>"$WORK/${recipe}-apply.err"; then
      echo "::error::recipe:apply ${recipe} exited non-zero" >&2
      cat "$WORK/${recipe}-apply.err" >&2 || true
      cat "$WORK/${recipe}-apply.json" >&2 || true
      exit 1
    fi
    php -r '
      $d = json_decode((string) file_get_contents($argv[1]), true);
      $r = $d["result"] ?? null;
      if (($d["ok"] ?? false) !== true || !is_array($r) || ($r["ok"] ?? false) !== true || ($r["applied"] ?? false) !== true) {
          fwrite(STDERR, "recipe:apply failed: " . file_get_contents($argv[1]) . "\n");
          exit(1);
      }
      if (($r["kind"] ?? null) !== $argv[2]) {
          fwrite(STDERR, "apply kind mismatch\n");
          exit(1);
      }
      $remaining = json_encode($r["remaining"] ?? []);
      if (str_contains($remaining, "plugins.register") || str_contains($remaining, "plugins:register")) {
          fwrite(STDERR, "stale plugins.register guidance left in remaining: " . $remaining . "\n");
          exit(1);
      }
      if (stripos($remaining, "Once it is registered") !== false) {
          fwrite(STDERR, "stale Once it is registered guidance left in remaining: " . $remaining . "\n");
          exit(1);
      }
    ' "$WORK/${recipe}-apply.json" "$expected_kind"

    vendor/bin/phpunit --fail-on-warning --fail-on-phpunit-warning < /dev/null >/dev/null
    vendor/bin/phpstan analyse --no-progress --memory-limit=1G >/dev/null
    PHP_CS_FIXER_IGNORE_ENV=1 vendor/bin/php-cs-fixer fix --dry-run --diff config/plugins.php >/dev/null
    php bin/coa doctor --ci >/dev/null
  )
  verify_candidate_in_lock "$house"
}

echo "=== 3. All 5 shipped recipes E2E ==="
(
  cd "$WORK/base"
  php bin/coa recipe:list --json >"$WORK/recipe-list.json"
  php -r '
    $d = json_decode((string) file_get_contents($argv[1]), true);
    $r = $d["result"] ?? null;
    $expected = [
      "notes" => "starter",
      "web-forms-live" => "starter",
      "api-sql-auth" => "scaffold",
      "saas-multitenant" => "scaffold",
      "worker-jobs" => "scaffold",
    ];
    $seen = [];
    foreach ($r["recipes"] ?? [] as $row) {
        if (($row["valid"] ?? false) !== true) exit(1);
        $seen[$row["name"]] = $row["kind"] ?? null;
    }
    ksort($expected); ksort($seen);
    if (($d["ok"] ?? false) !== true || $seen !== $expected) exit(1);
  ' "$WORK/recipe-list.json"
)

# 3a. notes
apply_recipe "notes" "starter"
port="$(pick_port)"
start_server "$WORK/house-notes" "$port" "/notes"
status=$(curl -s -D "$WORK/notes.hdr" -o "$WORK/notes.body" -w '%{http_code}' -H 'Accept: application/json' "http://127.0.0.1:${port}/notes")
test "$status" = "200"
grep -qi '^content-security-policy:' "$WORK/notes.hdr"
status=$(curl -s -o "$WORK/notes-401.body" -w '%{http_code}' -X POST -H 'Content-Type: application/json' -d '{"title":"x","done":false}' "http://127.0.0.1:${port}/notes")
test "$status" = "401"
grep -Fq 'capabilities:enable milpa/auth --sign' "$WORK/notes-401.body"
stop_procs
echo "PASS recipe notes (PHPUnit + PHPStan + CS-Fixer + doctor --ci + GET 200 + POST 401 --sign)"

# 3b. web-forms-live (curl + Chromium CDP + CLI + var/inquiries.json)
apply_recipe "web-forms-live" "starter"
port="$(pick_port)"
start_server "$WORK/house-web-forms-live" "$port" "/contacts"

status=$(curl -s -D "$WORK/c-get.hdr" -c "$WORK/c.cookies" -o "$WORK/c-get.body" -w '%{http_code}' "http://127.0.0.1:${port}/contacts")
test "$status" = "200"
grep -qi '^content-security-policy:' "$WORK/c-get.hdr"
grep -Fq '<link rel="icon" type="image/svg+xml" href="/design/milpa-app-icon.svg">' "$WORK/c-get.body"
grep -Fq '<link rel="stylesheet" href="/design/milpa-fonts.css">' "$WORK/c-get.body"
grep -Fq '<link rel="stylesheet" href="/design/milpa-tokens.css">' "$WORK/c-get.body"
grep -Fq '<link rel="stylesheet" href="/contacts.css">' "$WORK/c-get.body"
csrf=$(php -r '
  $h = (string) file_get_contents($argv[1]);
  if (!preg_match("/name=\"_csrf\"\s+value=\"([^\"]+)\"/", $h, $m)) exit(1);
  echo html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, "UTF-8");
' "$WORK/c-get.body")

status=$(curl -s -o /dev/null -w '%{http_code}' -X POST --data-urlencode "name=No" --data-urlencode "email=no@example.test" --data-urlencode "message=No" "http://127.0.0.1:${port}/contacts")
test "$status" = "403"

status=$(curl -s -b "$WORK/c.cookies" -o "$WORK/c-422.body" -w '%{http_code}' -X POST --data-urlencode "_csrf=${csrf}" --data-urlencode "name=" --data-urlencode "email=bad" --data-urlencode "message=" "http://127.0.0.1:${port}/contacts")
test "$status" = "422"

status=$(curl -s -c "$WORK/c2.cookies" -o "$WORK/c-get2.body" -w '%{http_code}' "http://127.0.0.1:${port}/contacts")
test "$status" = "200"
csrf2=$(php -r '
  $h = (string) file_get_contents($argv[1]);
  if (!preg_match("/name=\"_csrf\"\s+value=\"([^\"]+)\"/", $h, $m)) exit(1);
  echo html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, "UTF-8");
' "$WORK/c-get2.body")
status=$(curl -s -b "$WORK/c2.cookies" -o "$WORK/c-201.body" -w '%{http_code}' -X POST --data-urlencode "_csrf=${csrf2}" --data-urlencode "name=Ada Curl" --data-urlencode "email=ada@example.test" --data-urlencode "message=Curl smoke" "http://127.0.0.1:${port}/contacts")
test "$status" = "201"
test -f "$WORK/house-web-forms-live/var/inquiries.json" || { echo "::error::expected var/inquiries.json after submission" >&2; exit 1; }

# Headless browser CDP on /contacts (creates record #2, proves styles + 0 errors + 0 autofill hints)
run_cdp "contacts" "http://127.0.0.1:${port}/contacts"
stop_procs

(
  cd "$WORK/house-web-forms-live"
  php bin/coa contacts:submit_inquiry --name="Grace CLI" --email="cli@example.test" --message="Shared op" --sign --json >"$WORK/c-cli.json"
  php -r '$d=json_decode((string)file_get_contents($argv[1]),true); if(($d["ok"]??false)!==true || (int)($d["result"]["id"]??0)!==3) exit(1);' "$WORK/c-cli.json"
)
echo "PASS recipe web-forms-live (PHPUnit + PHPStan + CS-Fixer + doctor --ci + curl + Chromium CDP + var/inquiries.json + CLI #3)"

# 3c. SQL scaffold recipes
verify_sql_scaffold() {
  local recipe="$1"
  local expected_migration="$2"
  local expected_op="$3"
  apply_recipe "$recipe" "scaffold"
  (
    cd "$WORK/house-${recipe}"
    php bin/coa | awk '{print $1}' | grep -Fxq "$expected_op"
    php bin/coa db:status --json >"$WORK/${recipe}-before.json"
    php -r '
      $d = json_decode((string) file_get_contents($argv[1]), true);
      $p = $d["result"]["pending"] ?? [];
      if (($d["ok"] ?? false) !== true || !is_array($p) || count($p) < 1 || stripos(json_encode($p), $argv[2]) === false) exit(1);
    ' "$WORK/${recipe}-before.json" "$expected_migration"
    php bin/coa db:migrate --sign --json >"$WORK/${recipe}-migrate.json"
    php -r '
      $d = json_decode((string) file_get_contents($argv[1]), true);
      $e = $d["result"]["executed"] ?? [];
      if (($d["ok"] ?? false) !== true || !is_array($e) || count($e) < 1 || stripos(json_encode($e), $argv[2]) === false) exit(1);
    ' "$WORK/${recipe}-migrate.json" "$expected_migration"
    php bin/coa db:status --json >"$WORK/${recipe}-after.json"
    php -r '
      $d = json_decode((string) file_get_contents($argv[1]), true);
      $r = $d["result"] ?? [];
      if (($d["ok"] ?? false) !== true || count($r["pending"] ?? [1]) !== 0 || count($r["applied"] ?? []) < 1) exit(1);
    ' "$WORK/${recipe}-after.json"
  )
  echo "PASS recipe ${recipe} (PHPUnit + PHPStan + CS-Fixer + doctor --ci + ${expected_op} + ${expected_migration} pending -> applied)"
}

verify_sql_scaffold "api-sql-auth" "items" "items:create"
verify_sql_scaffold "saas-multitenant" "workspaces" "workspaces:create"
verify_sql_scaffold "worker-jobs" "deliveries" "notifications:enqueue"

if [ -n "$CANDIDATE_PKG" ] && [ ! -s "$WORK/candidate-exercised" ]; then
  echo "::error::candidate ${CANDIDATE_PKG} ${CANDIDATE_VER} was never installed from path in any verified house" >&2
  exit 2
fi

# 4. Write clean Markdown summary (stdout + GITHUB_STEP_SUMMARY)
PHPUNIT_SUMMARY=$(grep -E '^OK \(' "$WORK/base-phpunit.txt" | tail -n 1 || echo "OK")
OPS_COUNT=$(cat "$WORK/ops-count.txt")
MCP_COUNT=$(cat "$WORK/mcp-tools-count.txt")
SUMMARY_MD=$(cat <<EOF
## Pre-release Smoke Report — \`milpa/framework ${FRAMEWORK_VER}\`

- **Candidate:** \`${CANDIDATE_USED}\`
- **Base house:** ${PHPUNIT_SUMMARY}, PHPStan 0 errors, php-cs-fixer 0 diffs, \`${OPS_COUNT}\` CLI ops, \`foundation:found --dry-run\` normalized, \`serve --dry-run --json\` OK, \`recipe:try\` → \`sandbox:list\` → \`sandbox:discard\` OK
- **HTTP & Strict CSP:** \`GET /\` 200 (Strict CSP, nosniff, X-Frame-Options, Permissions-Policy), \`HEAD /\` 200 (0 B + Content-Length), \`/nope\` 404 text & JSON, \`/design/nope.css\` 404 with body
- **MCP stdio:** \`${MCP_COUNT}\` tools via JSON-RPC \`initialize\` + \`tools/list\`
- **Headless browser CDP (\`/\` & \`/contacts\`):** 0 HTTP >= 400 errors, 0 \`/favicon.ico\`, 0 JS exceptions, 0 console errors, 0 CSP issues, 0 autofill hints, exact Milpa dark tokens computed
- **All 5 recipes (each passing PHPUnit + PHPStan + \`config/plugins.php\` CS-Fixer + \`doctor --ci\`):**
  - \`notes\` (starter): \`GET /notes\` 200, \`POST /notes\` 401 with \`--sign\`
  - \`web-forms-live\` (starter): 200/403/422/201 + 3 CSS 200 + \`var/inquiries.json\` + Chromium CDP #2 + CLI #3
  - \`api-sql-auth\` (scaffold): \`items:create\` + SQL migration pending → applied
  - \`saas-multitenant\` (scaffold): \`workspaces:create\` + SQL migration pending → applied
  - \`worker-jobs\` (scaffold): \`notifications:enqueue\` + SQL migration pending → applied
EOF
)
echo ""
echo "$SUMMARY_MD"
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
  printf '%s\n' "$SUMMARY_MD" >> "$GITHUB_STEP_SUMMARY"
fi
echo "PRE_RELEASE_SMOKE_PASSED"
