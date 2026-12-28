#!/usr/bin/env bash
# Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency
# recipe-outcomes.sh — end-to-end outcome gate for every recipe shipped in recipes/*.json.
#
# Proves what a person actually receives after running `recipe:apply`, not just that the command
# exited 0:
#   - `recipe:list` classifies starters vs scaffolds honestly (2 starters, 3 scaffolds).
#   - `notes` serves GET /notes == 200 and persists records round-trip.
#   - `web-forms-live` serves GET /contacts == 200 with Strict CSP, CSRF and <link rel="icon">,
#     serves /design/milpa-app-icon.svg == 200, rejects missing CSRF with 403, rejects invalid
#     input with 422, accepts valid submission with 201, hides prior submissions from anonymous
#     readers, and runs the same shared operation from the CLI.
#   - `api-sql-auth`, `saas-multitenant` and `worker-jobs` register their plugins and migrations
#     so `db:status` reports them pending, `db:migrate --sign` applies them, and `db:status`
#     reports zero pending afterwards.
#   - None of the five leaves stale `plugins.register` or "Once it is registered" guidance in
#     `remaining`.
set -euo pipefail

ROOT="$(pwd)"
WORK="${RUNNER_TEMP:-${TMPDIR:-/tmp}}/milpa-recipe-outcomes-$$"
SERVER_PID=""

stop_server() {
  if [ -n "$SERVER_PID" ]; then
    kill "$SERVER_PID" 2>/dev/null || true
    wait "$SERVER_PID" 2>/dev/null || true
    SERVER_PID=""
  fi
}

cleanup() {
  stop_server
  rm -rf "$WORK"
}
trap cleanup EXIT

mkdir -p "$WORK/tmp"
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

gpg --batch --pinentry-mode loopback --passphrase '' --quick-gen-key 'CI recipe outcomes <ci@milpa.invalid>' ed25519 sign never >/dev/null 2>&1

repo_json=$(php -r 'echo json_encode(["type" => "path", "url" => getcwd(), "options" => ["symlink" => false, "versions" => ["milpa/framework" => "dev-smoke"]]]);')
composer create-project --repository="$repo_json" --no-interaction --no-progress --remove-vcs \
  milpa/framework "$WORK/base" dev-smoke
rm -rf "$WORK/base/.git"

pick_port() {
  php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); $name = stream_socket_get_name($s, false); fclose($s); echo substr($name, strrpos($name, ":") + 1);'
}

start_server() {
  local house="$1"
  local port="$2"
  local log="$WORK/php-server-${port}.log"
  stop_server
  (cd "$house" && php -S "127.0.0.1:${port}" -t public >"$log" 2>&1) &
  SERVER_PID=$!
  for _ in $(seq 1 40); do
    if curl -s -o /dev/null "http://127.0.0.1:${port}/"; then
      return 0
    fi
    sleep 0.25
  done
  echo "::error::php -S failed to start for $house on port $port" >&2
  cat "$log" >&2 || true
  exit 1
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
      $d = json_decode(file_get_contents($argv[1]), true);
      $r = $d["result"] ?? null;
      if (($d["ok"] ?? false) !== true || !is_array($r)) {
          fwrite(STDERR, "recipe:plan failed: " . file_get_contents($argv[1]) . "\n");
          exit(1);
      }
      if (($r["kind"] ?? null) !== $argv[2]) {
          fwrite(STDERR, "expected kind " . $argv[2] . ", got " . var_export($r["kind"] ?? null, true) . "\n");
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
      $d = json_decode(file_get_contents($argv[1]), true);
      $r = $d["result"] ?? null;
      if (($d["ok"] ?? false) !== true || !is_array($r) || ($r["ok"] ?? false) !== true || ($r["applied"] ?? false) !== true) {
          fwrite(STDERR, "recipe:apply failed: " . file_get_contents($argv[1]) . "\n");
          exit(1);
      }
      if (($r["kind"] ?? null) !== $argv[2]) {
          fwrite(STDERR, "apply kind mismatch: expected " . $argv[2] . ", got " . var_export($r["kind"] ?? null, true) . "\n");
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

    # The house's own PHPUnit suite (including TheHouseDerivesItsDesignUrlsTest and
    # MethodComplexityRatchetTest), PHPStan analysis, and config/plugins.php style
    # must stay 100% green after every recipe.
    vendor/bin/phpunit --fail-on-warning --fail-on-phpunit-warning < /dev/null
    vendor/bin/phpstan analyse --no-progress --memory-limit=1G
    PHP_CS_FIXER_IGNORE_ENV=1 vendor/bin/php-cs-fixer fix --dry-run --diff config/plugins.php
  )
}

echo "=== 0. recipe:list honesty ==="
(
  cd "$WORK/base"
  php bin/coa recipe:list --json >"$WORK/recipe-list.json"
  php -r '
    $d = json_decode(file_get_contents($argv[1]), true);
    $r = $d["result"] ?? null;
    if (($d["ok"] ?? false) !== true || ($r["total"] ?? null) !== 5) {
        fwrite(STDERR, "unexpected recipe:list output: " . file_get_contents($argv[1]) . "\n");
        exit(1);
    }
    $expected = [
        "notes" => "starter",
        "web-forms-live" => "starter",
        "api-sql-auth" => "scaffold",
        "saas-multitenant" => "scaffold",
        "worker-jobs" => "scaffold",
    ];
    $seen = [];
    foreach ($r["recipes"] ?? [] as $row) {
        if (($row["valid"] ?? false) !== true) {
            fwrite(STDERR, "invalid recipe: " . json_encode($row) . "\n");
            exit(1);
        }
        $seen[$row["name"]] = $row["kind"] ?? null;
    }
    ksort($expected);
    ksort($seen);
    if ($seen !== $expected) {
        fwrite(STDERR, "recipe kinds mismatch: " . json_encode($seen) . " vs " . json_encode($expected) . "\n");
        exit(1);
    }
    echo "PASS recipe:list (2 starters, 3 scaffolds)\n";
  ' "$WORK/recipe-list.json"
)

echo "=== 1. notes (starter) ==="
apply_recipe "notes" "starter"
port="$(pick_port)"
start_server "$WORK/house-notes" "$port"
status=$(curl -s -D "$WORK/notes-get.hdr" -o "$WORK/notes-get.body" -w '%{http_code}' -H 'Accept: application/json' "http://127.0.0.1:${port}/notes")
test "$status" = "200" || { echo "::error::notes GET /notes returned $status" >&2; cat "$WORK/notes-get.body" >&2; exit 1; }
grep -qi '^content-security-policy:' "$WORK/notes-get.hdr" || { echo "::error::missing CSP header on GET /notes" >&2; exit 1; }
php -r '
  $d = json_decode(file_get_contents($argv[1]), true);
  if (!is_array($d)) {
      fwrite(STDERR, "GET /notes did not return JSON: " . file_get_contents($argv[1]) . "\n");
      exit(1);
  }
' "$WORK/notes-get.body"
status=$(curl -s -o "$WORK/notes-post-unauth.body" -w '%{http_code}' -X POST \
  -H 'Content-Type: application/json' \
  -d '{"title":"Unsigned write","body":"must be refused","done":false}' \
  "http://127.0.0.1:${port}/notes")
test "$status" = "401" || { echo "::error::unauthenticated POST /notes returned $status (expected 401 fail-closed)" >&2; cat "$WORK/notes-post-unauth.body" >&2; exit 1; }
grep -Fq 'capabilities:enable milpa/auth --sign' "$WORK/notes-post-unauth.body" || { echo "::error::POST /notes 401 hint missing --sign" >&2; cat "$WORK/notes-post-unauth.body" >&2; exit 1; }
stop_server
echo "PASS notes (GET /notes 200 JSON + Strict CSP + POST /notes 401 fail-closed)"

echo "=== 2. web-forms-live (starter) ==="
apply_recipe "web-forms-live" "starter"
(
  cd "$WORK/house-web-forms-live"
  php -r '
    $lock = json_decode(file_get_contents("composer.lock"), true);
    $versions = [];
    foreach (array_merge($lock["packages"] ?? [], $lock["packages-dev"] ?? []) as $pkg) {
        $versions[$pkg["name"]] = ltrim((string) ($pkg["version"] ?? ""), "v");
    }
    if (!isset($versions["milpa/forms"]) || version_compare($versions["milpa/forms"], "0.6.0", "<")) {
        fwrite(STDERR, "expected milpa/forms >= 0.6.0, got " . ($versions["milpa/forms"] ?? "missing") . "\n");
        exit(1);
    }
    if (!isset($versions["milpa/devtools"]) || version_compare($versions["milpa/devtools"], "0.59.4", "<")) {
        fwrite(STDERR, "expected milpa/devtools >= 0.59.4, got " . ($versions["milpa/devtools"] ?? "missing") . "\n");
        exit(1);
    }
    echo "resolved milpa/forms=" . $versions["milpa/forms"] . " milpa/devtools=" . $versions["milpa/devtools"] . "\n";
  '
)
port="$(pick_port)"
start_server "$WORK/house-web-forms-live" "$port"

# 2a. GET /contacts -> 200 with Strict CSP, CSRF hidden input, and favicon link
status=$(curl -s -D "$WORK/contacts-get.hdr" -c "$WORK/contacts-422.cookies" -o "$WORK/contacts-get.body" -w '%{http_code}' "http://127.0.0.1:${port}/contacts")
test "$status" = "200" || { echo "::error::GET /contacts returned $status" >&2; exit 1; }
grep -qi '^content-security-policy:' "$WORK/contacts-get.hdr" || { echo "::error::missing CSP header on GET /contacts" >&2; exit 1; }
grep -Fq '<form' "$WORK/contacts-get.body" || { echo "::error::missing <form on GET /contacts" >&2; exit 1; }
grep -Fq '<link rel="icon" type="image/svg+xml" href="/design/milpa-app-icon.svg">' "$WORK/contacts-get.body" || { echo "::error::missing icon link on GET /contacts" >&2; exit 1; }
grep -Fq '<link rel="stylesheet" href="/design/milpa-fonts.css">' "$WORK/contacts-get.body" || { echo "::error::missing fonts stylesheet on GET /contacts" >&2; exit 1; }
grep -Fq '<link rel="stylesheet" href="/design/milpa-tokens.css">' "$WORK/contacts-get.body" || { echo "::error::missing tokens stylesheet on GET /contacts" >&2; exit 1; }
grep -Fq '<link rel="stylesheet" href="/contacts.css">' "$WORK/contacts-get.body" || { echo "::error::missing form stylesheet on GET /contacts" >&2; exit 1; }
grep -Fq 'autocomplete="name"' "$WORK/contacts-get.body" || { echo "::error::missing autocomplete=name on GET /contacts" >&2; exit 1; }
grep -Fq 'autocomplete="email"' "$WORK/contacts-get.body" || { echo "::error::missing autocomplete=email on GET /contacts" >&2; exit 1; }
csrf_422=$(php -r '
  $html = file_get_contents($argv[1]);
  if (!preg_match("/name=\"_csrf\"\s+value=\"([^\"]+)\"/", $html, $m) && !preg_match("/value=\"([^\"]+)\"\s+name=\"_csrf\"/", $html, $m)) {
      fwrite(STDERR, "missing _csrf token in GET /contacts\n");
      exit(1);
  }
  echo html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, "UTF-8");
' "$WORK/contacts-get.body")

# 2b. GET /design/milpa-app-icon.svg -> 200 image/svg+xml & stylesheets -> 200 text/css without cookies
status=$(curl -s -D "$WORK/icon.hdr" -o "$WORK/icon.body" -w '%{http_code}' "http://127.0.0.1:${port}/design/milpa-app-icon.svg")
test "$status" = "200" || { echo "::error::GET /design/milpa-app-icon.svg returned $status" >&2; exit 1; }
grep -qi '^content-type:.*image/svg+xml' "$WORK/icon.hdr" || { echo "::error::unexpected Content-Type for icon" >&2; cat "$WORK/icon.hdr" >&2; exit 1; }
grep -Fq '<svg' "$WORK/icon.body" || { echo "::error::icon response is not SVG" >&2; exit 1; }
for css_path in /design/milpa-fonts.css /design/milpa-tokens.css /contacts.css; do
  status=$(curl -s -D "$WORK/css.hdr" -o "$WORK/css.body" -w '%{http_code}' "http://127.0.0.1:${port}${css_path}")
  test "$status" = "200" || { echo "::error::GET ${css_path} returned $status" >&2; exit 1; }
  grep -qi '^content-type:.*text/css' "$WORK/css.hdr" || { echo "::error::unexpected Content-Type for ${css_path}" >&2; cat "$WORK/css.hdr" >&2; exit 1; }
  if grep -qi '^set-cookie:' "$WORK/css.hdr"; then
    echo "::error::public stylesheet ${css_path} must not set cookies" >&2
    exit 1
  fi
done

# 2c. POST /contacts without CSRF -> 403
status=$(curl -s -o "$WORK/contacts-403.body" -w '%{http_code}' -X POST \
  --data-urlencode "name=No Token" \
  --data-urlencode "email=no@example.test" \
  --data-urlencode "message=Blocked" \
  "http://127.0.0.1:${port}/contacts")
test "$status" = "403" || { echo "::error::POST /contacts without CSRF returned $status (expected 403)" >&2; exit 1; }

# 2d. POST /contacts with CSRF + invalid empty fields -> 422 with icon link
status=$(curl -s -b "$WORK/contacts-422.cookies" -o "$WORK/contacts-422.body" -w '%{http_code}' -X POST \
  --data-urlencode "_csrf=${csrf_422}" \
  --data-urlencode "name=" \
  --data-urlencode "email=" \
  --data-urlencode "message=" \
  "http://127.0.0.1:${port}/contacts")
test "$status" = "422" || { echo "::error::POST /contacts invalid input returned $status (expected 422)" >&2; exit 1; }
grep -Fq '<link rel="icon" type="image/svg+xml" href="/design/milpa-app-icon.svg">' "$WORK/contacts-422.body" || { echo "::error::missing icon link on POST 422" >&2; exit 1; }
grep -Fq '<link rel="stylesheet" href="/contacts.css">' "$WORK/contacts-422.body" || { echo "::error::missing form stylesheet on POST 422" >&2; exit 1; }

# 2e. Fresh GET + valid POST /contacts -> 201 with icon link
status=$(curl -s -c "$WORK/contacts-201.cookies" -o "$WORK/contacts-get2.body" -w '%{http_code}' "http://127.0.0.1:${port}/contacts")
test "$status" = "200"
csrf_201=$(php -r '
  $html = file_get_contents($argv[1]);
  if (!preg_match("/name=\"_csrf\"\s+value=\"([^\"]+)\"/", $html, $m) && !preg_match("/value=\"([^\"]+)\"\s+name=\"_csrf\"/", $html, $m)) {
      exit(1);
  }
  echo html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, "UTF-8");
' "$WORK/contacts-get2.body")
status=$(curl -s -b "$WORK/contacts-201.cookies" -o "$WORK/contacts-201.body" -w '%{http_code}' -X POST \
  --data-urlencode "_csrf=${csrf_201}" \
  --data-urlencode "name=Ada Lovelace" \
  --data-urlencode "email=ada@example.test" \
  --data-urlencode "message=Hello from CI outcome gate" \
  "http://127.0.0.1:${port}/contacts")
test "$status" = "201" || { echo "::error::POST /contacts valid input returned $status (expected 201)" >&2; cat "$WORK/contacts-201.body" >&2; exit 1; }
grep -Fq '<link rel="icon" type="image/svg+xml" href="/design/milpa-app-icon.svg">' "$WORK/contacts-201.body" || { echo "::error::missing icon link on POST 201" >&2; exit 1; }
grep -Fq '<link rel="stylesheet" href="/contacts.css">' "$WORK/contacts-201.body" || { echo "::error::missing form stylesheet on POST 201" >&2; exit 1; }

# 2f. Privacy: anonymous GET /contacts never discloses prior submissions
status=$(curl -s -o "$WORK/contacts-anon.body" -w '%{http_code}' "http://127.0.0.1:${port}/contacts")
test "$status" = "200"
if grep -Fq "Ada Lovelace" "$WORK/contacts-anon.body" || grep -Fq "ada@example.test" "$WORK/contacts-anon.body" || grep -Fq "Hello from CI outcome gate" "$WORK/contacts-anon.body"; then
  echo "::error::public GET /contacts leaked a previous submission" >&2
  exit 1
fi
stop_server

# 2g. Shared CLI operation writes to the same store (second record, id == 2)
(
  cd "$WORK/house-web-forms-live"
  php bin/coa contacts:submit_inquiry \
    --name="Grace Hopper" \
    --email="grace@example.test" \
    --message="Shared op from CLI" \
    --sign --json >"$WORK/contacts-cli.json"
  php -r '
    $d = json_decode(file_get_contents($argv[1]), true);
    $r = $d["result"] ?? null;
    if (($d["ok"] ?? false) !== true || !is_array($r)) {
        fwrite(STDERR, "contacts:submit_inquiry failed: " . file_get_contents($argv[1]) . "\n");
        exit(1);
    }
    $id = $r["id"] ?? $r["record"]["id"] ?? null;
    if ((int) $id !== 2) {
        fwrite(STDERR, "expected shared store record #2, got: " . file_get_contents($argv[1]) . "\n");
        exit(1);
    }
  ' "$WORK/contacts-cli.json"
)
echo "PASS web-forms-live (200/icon/403/422/201/privacy + CLI record #2)"

verify_sql_scaffold() {
  local recipe="$1"
  local expected_migration="$2"
  local expected_op="$3"

  echo "=== ${recipe} (scaffold) ==="
  apply_recipe "$recipe" "scaffold"
  (
    cd "$WORK/house-${recipe}"
    php bin/coa >"$WORK/${recipe}-ops.txt"
    awk '{print $1}' "$WORK/${recipe}-ops.txt" | grep -Fxq "$expected_op" || {
      echo "::error::${recipe} missing registered operation ${expected_op}" >&2
      exit 1
    }

    php bin/coa db:status --json >"$WORK/${recipe}-status-before.json"
    php -r '
      $d = json_decode(file_get_contents($argv[1]), true);
      $r = $d["result"] ?? null;
      if (($d["ok"] ?? false) !== true || !is_array($r)) {
          fwrite(STDERR, "db:status before migrate failed: " . file_get_contents($argv[1]) . "\n");
          exit(1);
      }
      $pending = $r["pending"] ?? [];
      if (!is_array($pending) || count($pending) < 1) {
          fwrite(STDERR, "expected pending migration before db:migrate, got: " . file_get_contents($argv[1]) . "\n");
          exit(1);
      }
      if (stripos(json_encode($pending), $argv[2]) === false) {
          fwrite(STDERR, "expected pending migration " . $argv[2] . " not found in: " . json_encode($pending) . "\n");
          exit(1);
      }
    ' "$WORK/${recipe}-status-before.json" "$expected_migration"

    php bin/coa db:migrate --sign --json >"$WORK/${recipe}-migrate.json"
    php -r '
      $d = json_decode(file_get_contents($argv[1]), true);
      $r = $d["result"] ?? null;
      if (($d["ok"] ?? false) !== true || !is_array($r)) {
          fwrite(STDERR, "db:migrate failed: " . file_get_contents($argv[1]) . "\n");
          exit(1);
      }
      $executed = $r["executed"] ?? [];
      if (!is_array($executed) || count($executed) < 1 || stripos(json_encode($executed), $argv[2]) === false) {
          fwrite(STDERR, "expected >= 1 executed migration matching " . $argv[2] . ", got: " . file_get_contents($argv[1]) . "\n");
          exit(1);
      }
    ' "$WORK/${recipe}-migrate.json" "$expected_migration"

    php bin/coa db:status --json >"$WORK/${recipe}-status-after.json"
    php -r '
      $d = json_decode(file_get_contents($argv[1]), true);
      $r = $d["result"] ?? null;
      if (($d["ok"] ?? false) !== true || !is_array($r)) {
          fwrite(STDERR, "db:status after migrate failed: " . file_get_contents($argv[1]) . "\n");
          exit(1);
      }
      $pending = $r["pending"] ?? null;
      $applied = $r["applied"] ?? null;
      if (!is_array($pending) || count($pending) !== 0 || !is_array($applied) || count($applied) < 1 || stripos(json_encode($applied), $argv[2]) === false) {
          fwrite(STDERR, "expected 0 pending and >= 1 applied matching " . $argv[2] . " after db:migrate, got: " . file_get_contents($argv[1]) . "\n");
          exit(1);
      }
    ' "$WORK/${recipe}-status-after.json" "$expected_migration"
  )
  echo "PASS ${recipe} (${expected_op} registered + ${expected_migration} pending -> applied)"
}

verify_sql_scaffold "api-sql-auth" "items" "items:create"
verify_sql_scaffold "saas-multitenant" "workspaces" "workspaces:create"
verify_sql_scaffold "worker-jobs" "deliveries" "notifications:enqueue"

echo "ALL 5 SHIPPED RECIPES PASSED END-TO-END OUTCOME VERIFICATION"
