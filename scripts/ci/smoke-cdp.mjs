// Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency
// Headless Chrome/Chromium CDP verifier used by scripts/ci/release-smoke.sh.
// Proves zero network errors, zero /favicon.ico 404s, zero JS exceptions, zero console errors,
// zero security/CSP audit issues, zero autofill hints, and exact Milpa dark tokens on / and /contacts.

const [mode, cdpPort, targetUrl] = process.argv.slice(2);
if (!mode || !cdpPort || !targetUrl || !["welcome", "contacts"].includes(mode)) {
  console.error("Usage: smoke-cdp.mjs <welcome|contacts> <cdpPort> <targetUrl>");
  process.exit(2);
}

const wait = (ms) => new Promise((r) => setTimeout(r, ms));

async function getWsUrl(port) {
  let lastErr = "no targets yet";
  for (let i = 0; i < 120; i++) {
    try {
      const res = await fetch(`http://127.0.0.1:${port}/json/list`);
      if (!res.ok) {
        lastErr = `HTTP ${res.status}`;
      } else {
        const targets = await res.json();
        const page = targets.find((t) => t.type === "page" && t.webSocketDebuggerUrl);
        if (page) return page.webSocketDebuggerUrl;
        lastErr = `targets=${JSON.stringify(targets.map((t) => t.type))}`;
      }
    } catch (err) {
      lastErr = err?.cause?.code || err?.message || String(err);
    }
    await wait(250);
  }
  throw new Error(`Timed out waiting for headless browser CDP target on 127.0.0.1:${port} (${lastErr})`);
}

const ws = new WebSocket(await getWsUrl(cdpPort));
await new Promise((resolve, reject) => {
  ws.addEventListener("open", resolve, { once: true });
  ws.addEventListener("error", reject, { once: true });
});

let nextId = 1;
const pending = new Map();
const requests = new Map();
const responses = [];
const loadingFailed = [];
const logEntries = [];
const exceptions = [];
const consoleErrors = [];
const auditIssues = [];
let loadWaiters = [];

ws.addEventListener("message", (ev) => {
  const msg = JSON.parse(ev.data);
  if (msg.id && pending.has(msg.id)) {
    const { resolve, reject } = pending.get(msg.id);
    pending.delete(msg.id);
    if (msg.error) reject(new Error(`${msg.error.code}: ${msg.error.message}`));
    else resolve(msg.result);
    return;
  }
  if (!msg.method) return;
  if (msg.method === "Network.requestWillBeSent") {
    requests.set(msg.params.requestId, { url: msg.params.request.url, method: msg.params.request.method });
  } else if (msg.method === "Network.responseReceived") {
    const req = requests.get(msg.params.requestId) || {};
    responses.push({
      url: msg.params.response.url,
      method: req.method || "GET",
      status: msg.params.response.status,
      mimeType: msg.params.response.mimeType,
    });
  } else if (msg.method === "Network.loadingFailed") {
    const req = requests.get(msg.params.requestId) || {};
    loadingFailed.push({ url: req.url || null, errorText: msg.params.errorText });
  } else if (msg.method === "Log.entryAdded") {
    logEntries.push(msg.params.entry);
  } else if (msg.method === "Runtime.exceptionThrown") {
    exceptions.push(msg.params.exceptionDetails);
  } else if (msg.method === "Runtime.consoleAPICalled") {
    if (msg.params.type === "error" || msg.params.type === "warning") {
      consoleErrors.push({ type: msg.params.type, args: msg.params.args });
    }
  } else if (msg.method === "Audits.issueAdded") {
    auditIssues.push(msg.params.issue);
  } else if (msg.method === "Page.loadEventFired") {
    const current = loadWaiters;
    loadWaiters = [];
    for (const r of current) r();
  }
});

function send(method, params = {}) {
  const id = nextId++;
  return new Promise((resolve, reject) => {
    pending.set(id, { resolve, reject });
    ws.send(JSON.stringify({ id, method, params }));
  });
}

function waitForLoad(timeoutMs = 10000) {
  return new Promise((resolve, reject) => {
    const timer = setTimeout(() => reject(new Error("Timed out waiting for Page.loadEventFired")), timeoutMs);
    loadWaiters.push(() => { clearTimeout(timer); resolve(); });
  });
}

await send("Page.enable");
await send("Network.enable");
await send("Log.enable");
await send("Runtime.enable");
await send("Audits.enable");
await send("Network.setCacheDisabled", { cacheDisabled: true });

const load1 = waitForLoad();
await send("Page.navigate", { url: targetUrl });
await load1;
await wait(900);

let details = {};
let modePass = false;

if (mode === "welcome") {
  const dom = (await send("Runtime.evaluate", {
    returnByValue: true,
    expression: `(() => ({
      title: document.title,
      bodyBg: getComputedStyle(document.body).backgroundColor,
      hasH1: Boolean(document.querySelector('h1')),
      iconHref: document.querySelector('link[rel="icon"]')?.getAttribute('href') || null,
    }))()`,
  })).result.value;
  const docRes = responses.find((r) => r.method === "GET" && (r.url === targetUrl || r.url === targetUrl + "/"));
  details = { dom, status: docRes?.status ?? null };
  modePass = docRes?.status === 200 && dom.hasH1 && dom.bodyBg === "rgb(23, 18, 13)";
} else {
  const styles = (await send("Runtime.evaluate", {
    returnByValue: true,
    expression: `(() => {
      const body = getComputedStyle(document.body);
      const main = getComputedStyle(document.querySelector('main'));
      const btn = getComputedStyle(document.querySelector('button[type="submit"]'));
      return {
        bodyBg: body.backgroundColor,
        mainBg: main.backgroundColor,
        btnBg: btn.backgroundColor,
        iconHref: document.querySelector('link[rel="icon"]')?.getAttribute('href') || null,
        nameAutocomplete: document.querySelector('[name="name"]')?.getAttribute('autocomplete') || null,
        emailAutocomplete: document.querySelector('[name="email"]')?.getAttribute('autocomplete') || null,
      };
    })()`,
  })).result.value;

  const load2 = waitForLoad();
  await send("Runtime.evaluate", {
    returnByValue: true,
    expression: `(() => {
      const setVal = (name, value) => {
        const el = document.querySelector('[name="' + name + '"]');
        el.value = value;
        el.dispatchEvent(new Event('input', { bubbles: true }));
      };
      setVal('name', 'Grace Browser');
      setVal('email', 'browser@example.test');
      setVal('message', 'Pre-release browser smoke');
      document.querySelector('button[type="submit"]').click();
    })()`,
  });
  await load2;
  await wait(800);

  const postText = (await send("Runtime.evaluate", {
    returnByValue: true,
    expression: `document.body.innerText`,
  })).result.value;

  await send("Network.clearBrowserCookies");
  const load3 = waitForLoad();
  await send("Page.navigate", { url: targetUrl });
  await load3;
  await wait(500);

  const leaks = (await send("Runtime.evaluate", {
    returnByValue: true,
    expression: `document.body.innerText.includes('Grace Browser') || document.body.innerText.includes('browser@example.test')`,
  })).result.value;

  const postRes = responses.find((r) => r.method === "POST" && r.url.endsWith("/contacts"));
  const cssReqs = responses.filter((r) => r.url.endsWith(".css"));
  details = { styles, post_status: postRes?.status ?? null, post_text: postText, privacy_leak: leaks, css_count: cssReqs.length };
  modePass =
    postRes?.status === 201 &&
    styles.bodyBg === "rgb(23, 18, 13)" &&
    styles.mainBg === "rgb(55, 47, 39)" &&
    styles.btnBg === "rgb(232, 177, 76)" &&
    styles.nameAutocomplete === "name" &&
    styles.emailAutocomplete === "email" &&
    cssReqs.length >= 3 &&
    cssReqs.every((r) => r.status === 200) &&
    postText.includes("#") &&
    !leaks;
}

ws.close();

const httpErrors = responses.filter((r) => r.status >= 400);
const faviconReqs = responses.filter((r) => r.url.endsWith("/favicon.ico"));
const iconReqs = responses.filter((r) => r.url.endsWith("/design/milpa-app-icon.svg"));
const autofillHints = auditIssues.filter(
  (i) => i.details?.genericIssueDetails?.errorType === "FormInputAssignedAutocompleteValueToIdOrNameAttributeError"
);
const securityIssues = auditIssues.filter((i) =>
  ["ContentSecurityPolicyIssue", "MixedContentIssue", "CorsIssue", "BlockedByResponseIssue", "CookieIssue"].includes(i.code)
);

const report = {
  mode,
  details,
  icon_requests: iconReqs.length,
  favicon_requests: faviconReqs.length,
  http_errors: httpErrors,
  loading_failed: loadingFailed,
  log_entries: logEntries,
  runtime_exceptions: exceptions,
  console_errors: consoleErrors,
  security_audit_issues: securityIssues,
  autofill_audit_hints: autofillHints,
  strict_pass:
    modePass &&
    iconReqs.length >= 1 &&
    iconReqs.every((r) => r.status === 200) &&
    faviconReqs.length === 0 &&
    httpErrors.length === 0 &&
    loadingFailed.length === 0 &&
    logEntries.length === 0 &&
    exceptions.length === 0 &&
    consoleErrors.length === 0 &&
    securityIssues.length === 0 &&
    autofillHints.length === 0,
};

console.log(JSON.stringify(report, null, 2));
if (!report.strict_pass) {
  process.exit(1);
}
