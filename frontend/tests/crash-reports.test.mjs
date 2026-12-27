import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, test } from "node:test";
import { describeCrash, isCrash, pagePattern, routePattern, xsrfToken } from "../lib/crash-reports/crash.js";
import { installDom, loadComponent } from "./support/dom.mjs";

installDom();
const { createElement } = await import("react");
const { cleanup, fireEvent, render, screen, waitFor } = await import("@testing-library/react");

const SETTING = "/admin/crash-reports/setting";
const asked = { offered: true, enabled: null, decided_at: null, sent: 0 };

let ui;
let server;
const stubs = "tests/support/crash-reports-stubs.js";
const load = () => loadComponent("tests/support/crash-reports-harness.jsx", {
  "@/lib/api/crash-reports": stubs,
  "@/lib/api/read": stubs,
  "@/lib/branding/get-branding": stubs,
  "@/hooks/use-refresh": "tests/support/use-refresh-stub.js",
  "@/components/ui/app-link": "tests/support/app-link-stub.jsx",
  "next/navigation": stubs,
  "next-intl/server": "tests/support/dashboard-intl-stub.js",
  "next/font/google": stubs,
  "./globals.css": stubs,
  sonner: "tests/support/sonner-stub.js",
});
before(async () => {
  document.documentElement.dataset.apiUrl = "https://api.panel.example";
  ui = await load();
  server = await loadComponent("lib/crash-reports/server-crash.js");
});

let sent;
const realFetch = globalThis.fetch;
beforeEach(() => {
  sent = [];
  globalThis.__toasts = [];
  globalThis.__crashReports = { answer: async () => ({}), reads: [], visits: [], responses: {}, pathname: "/applications/12/php", params: { application: "12" } };
  globalThis.fetch = async (url, options) => {
    sent.push({ url, ...options, body: JSON.parse(options.body) });
    return new Response(null, { status: 204 });
  };
  process.env.NEXT_PUBLIC_API_URL = "https://api.panel.example";
  process.env.NEXT_PUBLIC_APP_URL = "https://panel.example";
  document.documentElement.dataset.apiUrl = "https://api.panel.example";
  document.cookie = "XSRF-TOKEN=abc%3D%3D; path=/";
});
afterEach(() => {
  cleanup();
  globalThis.fetch = realFetch;
});

const show = (name, props) => render(createElement(ui.Providers, null, createElement(ui[name], props)));
const question = async (setting) => {
  globalThis.__crashReports.responses[SETTING] = setting ? { crash_reports: setting } : undefined;
  const element = await ui.CrashReportQuestionSection();
  return element ? render(createElement(ui.Providers, null, element)) : null;
};

describe("the question on the dashboard", () => {
  test("is asked while nobody has answered, with both answers alike and the way to the details", async () => {
    await question(asked);
    assert.ok(screen.getByRole("heading", { name: "Send crash reports to ServerAvatar?" }));
    assert.match(screen.getByRole("region", { name: "Crash reports" }).textContent, /Domains, IP addresses, names, files and passwords are never sent\. You can change your answer at any time\./);
    const yes = screen.getByRole("button", { name: "Yes, send reports" });
    const no = screen.getByRole("button", { name: "No, don't send" });
    // A yes that is easier than a no is no free choice.
    assert.equal(yes.className, no.className);
    assert.equal(screen.getByRole("link", { name: "What is sent?" }).getAttribute("href"), "/admin/error-logs/crash-reports");
  });

  for (const [what, setting] of [
    ["after a yes", { ...asked, enabled: true }],
    ["after a no", { ...asked, enabled: false }],
    ["on a panel without crash reports, such as a white label", { offered: false, enabled: null, sent: 0 }],
    ["when the panel can't tell", undefined],
  ]) {
    test(`isn't asked ${what}`, async () => assert.equal((await question(setting)) === null, true));
  }

  for (const [button, enabled, toast] of [
    ["Yes, send reports", true, "Crash reports are on. Thank you!"],
    ["No, don't send", false, "Crash reports are off. Nothing is sent."],
  ]) {
    test(`goes away with the answer “${button}”`, async () => {
      const answers = [];
      globalThis.__crashReports.answer = async (value) => answers.push(value);
      await question(asked);
      fireEvent.click(screen.getByRole("button", { name: button }));
      await waitFor(() => assert.equal(screen.queryByRole("region", { name: "Crash reports" }) === null, true));
      assert.deepEqual(answers, [enabled]);
      assert.deepEqual(globalThis.__toasts, [{ kind: "success", message: toast }]);
    });
  }

  test("stays when the answer couldn't be saved", async () => {
    globalThis.__crashReports.answer = async () => {
      throw new Error("no way");
    };
    await question(asked);
    fireEvent.click(screen.getByRole("button", { name: "Yes, send reports" }));
    await waitFor(() => assert.equal(globalThis.__toasts[0]?.kind, "error"));
    assert.equal(screen.getByRole("button", { name: "Yes, send reports" }).disabled, false);
  });
});

describe("the page about crash reports", () => {
  test("has the two answers first, then a switch", async () => {
    show("CrashReportCard", { setting: asked, brand: "ServerAvatar" });
    assert.ok(screen.getByText("Nobody has answered yet. Nothing is sent until you say yes."));
    fireEvent.click(screen.getByRole("button", { name: "Yes, send reports" }));
    assert.equal((await screen.findByRole("switch", { name: "Send crash reports to ServerAvatar" })).getAttribute("aria-checked"), "true");
  });

  test("can be switched off at any time", async () => {
    const answers = [];
    globalThis.__crashReports.answer = async (value) => answers.push(value);
    show("CrashReportCard", { setting: { ...asked, enabled: true, decided_at: "28-12-2026 10:00:00", sent: 3 }, brand: "ServerAvatar" });
    assert.ok(screen.getByText("On since Dec 28, 2026. 3 reports sent so far."));
    fireEvent.click(screen.getByRole("switch"));
    await waitFor(() => assert.equal(screen.getByRole("switch").getAttribute("aria-checked"), "false"));
    assert.deepEqual(answers, [false]);
  });

  test("shows a report word for word, and that one still waits", () => {
    const event = { exception: { values: [{ type: "TypeError" }] } };
    const report = { id: 1, kind: "page", title: "TypeError: x", place: "/applications/[id]/php", times: 4, sent_at: null, event };
    show("CrashReportList", { reports: [report, { ...report, id: 2, title: "second", times: 1, sent_at: "28-12-2026 10:00:00" }] });
    assert.ok(screen.getByText("Waiting to be sent"));
    assert.ok(screen.getByText("4 times"));
    fireEvent.click(screen.getByRole("button", { name: /TypeError: x/ }));
    assert.ok(screen.getByText("Exactly what will be sent"));
    assert.deepEqual(JSON.parse(document.querySelector("pre").textContent), event);
  });

  test("says that nothing was sent", () => {
    show("CrashReportList", { reports: [] });
    assert.ok(screen.getByText("Nothing sent so far"));
  });

  test("asks for the page in the address, and turns to the others", async () => {
    const meta = { current_page: 2, per_page: 50, total: 120, last_page: 3 };
    globalThis.__crashReports.responses["/admin/crash-reports"] = { crash_reports: { ...asked, reports: [] }, meta };
    assert.deepEqual((await ui.getCrashReports({ page: "2" })).meta, meta);
    await ui.getCrashReports({ page: "nonsense" });
    assert.deepEqual(globalThis.__crashReports.reads, [{ path: "/admin/crash-reports", page: 2 }, { path: "/admin/crash-reports", page: 1 }]);

    globalThis.__crashReports.query = "page=2";
    show("CrashReportPager", { meta });
    fireEvent.click(screen.getByRole("button", { name: "Go to page 3" }));
    fireEvent.click(screen.getByRole("button", { name: "Go to page 1" }));
    assert.deepEqual(globalThis.__crashReports.visits, ["/applications/12/php?page=3", "/applications/12/php"]);
  });

  test("shows one page of the list with the way to the others", async () => {
    const meta = { current_page: 2, per_page: 50, total: 120, last_page: 3 };
    const report = { id: 1, kind: "api", title: "TypeError: broken", place: "GET api/x", times: 1, sent_at: "28-12-2026 10:00:00", event: {} };
    globalThis.__crashReports.responses["/admin/crash-reports"] = { crash_reports: { ...asked, enabled: true, keep_days: 90, panel_id: "3f0c", reports: [report] }, meta };
    const at = (page) => ui.CrashReportsPage({ searchParams: Promise.resolve({ page }) });
    render(createElement(ui.Providers, null, await at("2")));
    assert.ok(screen.getByRole("button", { name: /TypeError: broken/ }));
    assert.equal(screen.getByRole("button", { name: "Go to page 2" }).getAttribute("aria-current"), "page");
    assert.ok(screen.getByText("What a command printed when it failed, and the end of the log when a panel update fails"));
    // Somebody comes back to a page that is gone, because old reports have been deleted.
    await assert.rejects(at("9"), /redirect \/admin\/error-logs\/crash-reports\?page=3/);
  });

  test("isn't there on a panel without crash reports", async () => {
    globalThis.__crashReports.status = 404;
    await assert.rejects(ui.CrashReportsPage({ searchParams: Promise.resolve({}) }), /not found/);
  });

  test("has nothing to turn with a single page", () => {
    show("CrashReportPager", { meta: { current_page: 1, per_page: 50, total: 50, last_page: 1 } });
    assert.equal(screen.queryAllByRole("button").length, 0);
  });

  test("is one line on the Error Log", () => {
    show("CrashReportLine", { setting: { ...asked, enabled: false } });
    assert.ok(screen.getByText("Off. Errors stay on this server."));
    assert.equal(screen.getByRole("link", { name: "Details" }).getAttribute("href"), "/admin/error-logs/crash-reports");
  });
});

describe("which errors are crashes", () => {
  test("an error in our code is", () => assert.equal(isCrash(new TypeError("x is undefined")), true));

  for (const error of [
    null,
    Object.assign(new Error("auth/me responded 429"), { name: "RateLimitedError" }),
    Object.assign(new Error("auth/me responded 503"), { name: "PanelUnavailableError" }),
    Object.assign(new Error("GET https://api.panel.example/api/x failed"), { name: "RequestFailedError" }),
    Object.assign(new Error("aborted"), { name: "AbortError" }),
    Object.assign(new Error("Loading chunk 12 failed."), { name: "ChunkLoadError" }),
    new TypeError("Failed to fetch dynamically imported module: https://panel.example/_next/static/chunks/a.js"),
    new Error("Failed to load chunk /_next/static/chunks/b.js from module 7"),
  ]) {
    test(`not ${error ? `${error.name}: ${error.message.slice(0, 40)}` : "no error at all"}`, () => assert.equal(isCrash(error), false));
  }
});

describe("the page in a report is a pattern", () => {
  test("in the browser", () => {
    assert.equal(pagePattern("/applications/12/php", { application: "12" }), "/applications/[application]/php");
    assert.equal(pagePattern("/files/M%C3%BCller/x", { path: ["Müller", "x"] }), "/files/[path]/[path]");
    assert.equal(pagePattern("/dashboard", {}), "/dashboard");
    assert.equal(pagePattern("/a/%E0%A4%A", { id: "7" }), "/a/%E0%A4%A");
  });

  test("on the server", () => {
    assert.equal(routePattern("/(app)/applications/[application]/php/page"), "/applications/[application]/php");
    assert.equal(routePattern("/(app)/dashboard/page"), "/dashboard");
    assert.equal(routePattern("/admin/error-logs"), "/admin/error-logs");
    assert.equal(routePattern("/page"), "/");
    assert.equal(routePattern(undefined), "/");
  });
});

test("nothing endless goes to the backend", () => {
  const crash = describeCrash({ name: "E".repeat(500), message: "m".repeat(9000), stack: "s".repeat(90000) }, "/p".repeat(900), "browser");
  assert.deepEqual([crash.name.length, crash.message.length, crash.stack.length, crash.page.length], [100, 2000, 20000, 500]);
  assert.deepEqual(describeCrash({}, "/x", "server"), { name: "Error", message: null, stack: null, page: "/x", side: "server" });
});

test("the token of a write is read from the cookies", () => {
  assert.equal(xsrfToken("a=1; XSRF-TOKEN=abc%3D%3D; b=2"), "abc==");
  assert.equal(xsrfToken("a=1"), null);
  assert.equal(xsrfToken(undefined), null);
});

describe("a page that crashes in the browser", () => {
  function Boundary({ error }) {
    ui.useCrashReport(error);
    return null;
  }
  const crash = (error) => render(createElement(Boundary, { error }));

  test("is told once, with the pattern of the page, also when the last error page has replaced the document", () => {
    delete document.documentElement.dataset.apiUrl;
    delete process.env.NEXT_PUBLIC_API_URL;
    const error = new TypeError("Cannot read properties of undefined (reading 'version')");
    const { rerender } = crash(error);
    globalThis.__crashReports.pathname = "/dashboard";
    rerender(createElement(Boundary, { error }));
    assert.equal(sent.length, 1);
    assert.equal(sent[0].url, "https://api.panel.example/api/crash-reports/page");
    assert.equal(sent[0].credentials, "include");
    assert.equal(sent[0].headers["X-XSRF-TOKEN"], "abc==");
    assert.deepEqual({ ...sent[0].body, stack: null }, { name: "TypeError", message: error.message, stack: null, page: "/applications/[application]/php", side: "browser" });
  });

  test("isn't told again when the server part has told", () => {
    crash(Object.assign(new Error("An error occurred in the Server Components render."), { digest: "123" }));
    assert.equal(sent.length, 0);
  });

  test("isn't told by a visitor without a session", () => {
    document.cookie = "XSRF-TOKEN=; path=/; max-age=0";
    crash(new TypeError("x"));
    assert.equal(sent.length, 0);
  });

  test("doesn't break any further when telling fails", async () => {
    globalThis.fetch = async () => {
      throw new Error("offline");
    };
    crash(new TypeError("x"));
    await new Promise((done) => setTimeout(done, 10));
  });

  // Seen on a server: the last error page crashed itself, and told the panel fifty times in ten seconds.
  test("tells three times at most, however often it crashes", () => {
    for (let i = 0; i < 9; i += 1) crash(new TypeError(`again ${i}`));
    // Two of the three were told in the tests above.
    assert.equal(sent.length, 1);
  });
});

describe("every error page tells", () => {
  for (const name of ["RootError", "AppError", "AdminError", "GlobalError"]) {
    test(name, async () => {
      // A fresh copy each time: one page load tells three times at most.
      const fresh = await load();
      const complain = console.error;
      // The last error page brings its own <html>, which React doesn't like inside a test's <div>.
      console.error = () => {};
      try {
        const { getByRole } = render(createElement(fresh.Providers, null, createElement(fresh[name], { error: new TypeError(`crash of ${name}`), reset() {} })));
        await waitFor(() => assert.ok(getByRole("button", { name: "Try again" })));
      } finally {
        console.error = complain;
      }
      assert.deepEqual(sent.map(({ body }) => body.message), [`crash of ${name}`]);
    });
  }
});

describe("a page that crashes while the server makes it", () => {
  const request = { path: "/applications/12/php", method: "GET", headers: { cookie: "session=s; XSRF-TOKEN=abc%3D%3D" } };
  const context = { routerKind: "App Router", routePath: "/(app)/applications/[application]/php/page", routeType: "render" };

  test("is told in the name of whoever asked for it", async () => {
    await server.reportServerCrash(new TypeError("x is undefined"), request, context);
    assert.equal(sent.length, 1);
    assert.equal(sent[0].headers.cookie, "session=s; XSRF-TOKEN=abc%3D%3D");
    assert.equal(sent[0].headers["X-XSRF-TOKEN"], "abc==");
    assert.equal(sent[0].headers.Origin, "https://panel.example");
    assert.equal(sent[0].body.page, "/applications/[application]/php");
    assert.equal(sent[0].body.side, "server");
  });

  test("isn't told without a sign-in, or for an error the page explains by itself", async () => {
    await server.reportServerCrash(new TypeError("x"), { headers: {} }, context);
    await server.reportServerCrash(new TypeError("x"), undefined, undefined);
    await server.reportServerCrash(Object.assign(new Error("x"), { name: "RequestFailedError" }), request, context);
    assert.equal(sent.length, 0);
  });

  test("is told by Next itself, which waits five seconds at most", async () => {
    const { onRequestError } = await loadComponent("instrumentation.js");
    const runtime = process.env.NEXT_RUNTIME;
    try {
      process.env.NEXT_RUNTIME = "edge";
      await onRequestError(new TypeError("x"), request, context);
      assert.equal(sent.length, 0);
      process.env.NEXT_RUNTIME = "nodejs";
      await onRequestError(new TypeError("x"), request, context);
    } finally {
      if (runtime === undefined) delete process.env.NEXT_RUNTIME;
      else process.env.NEXT_RUNTIME = runtime;
    }
    assert.equal(sent.length, 1);
    assert.equal(sent[0].signal instanceof AbortSignal && !sent[0].signal.aborted, true);
  });

  test("never becomes a second error", async () => {
    globalThis.fetch = async () => {
      throw new Error("no backend");
    };
    await server.reportServerCrash(new TypeError("x"), request, context);
  });
});
