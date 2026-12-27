import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { after, afterEach, before, beforeEach, describe, test } from "node:test";
import { locales } from "../i18n/routing.js";
import { availableUpdateSchema } from "../lib/schemas/panel-update.js";
import { installDom, loadComponent } from "./support/dom.mjs";

installDom();
const { createElement } = await import("react");
const { prerender } = await import("react-dom/static");
const { cleanup, fireEvent, render, screen, within } = await import("@testing-library/react");
const { IntlProvider } = await import("use-intl");

const messagesFor = (locale) => JSON.parse(readFileSync(`messages/${locale}.json`, "utf8"));
const en = messagesFor("en");
const NOTICE = "/admin/panel-update/available";
const newer = { installed_version: "8.0.4", available_version: "8.0.5", published_at: "2026-12-27T04:54:15Z", update_available: true };

let ui;
before(async () => {
  // A distinct entry path gives this file its own bundle.
  ui = await loadComponent("./tests/support/application-overview-harness.jsx", {
    "@/lib/api/read": "tests/support/application-overview-server.js",
    "@/lib/api/server-fetch": "tests/support/application-overview-server.js",
    "@/lib/permissions/get-permissions": "tests/support/application-overview-server.js",
    "@/components/applications/protection-card": "tests/support/application-overview-server.js",
    "@/lib/auth/get-current-user": "tests/support/current-user-stub.js",
    "next/headers": "tests/support/shell-stubs.js",
    "next-intl/server": "tests/support/dashboard-intl-stub.js",
    "@/lib/api/client": "tests/support/applications-client-stub.js",
    "@/hooks/use-refresh": "tests/support/use-refresh-stub.js",
    "@/components/ui/app-link": "tests/support/app-link-stub.jsx",
    "next/dynamic": "tests/support/next-dynamic-stub.jsx",
    "next/navigation": "tests/support/application-overview-server.js",
    sonner: "tests/support/sonner-stub.js",
  });
});

const forget = () => {
  document.cookie = "update_notice_hidden=; path=/; max-age=0";
};
beforeEach(() => {
  forget();
  ui.fixture.reads = [];
  ui.fixture.permissions = [{ level: "server", name: "dashboard", permissions: { view: true } }];
});
afterEach(cleanup);

// Two React renderers in one process (page and component tests) make React say so on every page.
const { error } = console;
before(() => {
  console.error = (...args) => (/multiple renderers concurrently/.test(args[0]) ? undefined : error(...args));
});
after(() => {
  console.error = error;
});

// The page as the server sends it, for someone who has just opened the dashboard.
async function dashboard(user, update) {
  globalThis.__currentUser = user;
  ui.fixture.responses = update ? { [NOTICE]: { panel_update: update } } : {};
  const { prelude } = await prerender(createElement(ui.ApplicationProviders, { messages: en }, await ui.DashboardPage()));
  const container = document.createElement("div");
  container.innerHTML = await new Response(prelude).text();
  return container;
}
// Parts that arrive late are sent hidden; a script the browser runs puts them in their place.
const hidden = true;
const notice = (container) => within(container).queryByRole("region", { name: "Update available", hidden });
const admin = { id: 1, username: "alex", is_admin: true };

describe("the dashboard", () => {
  test("tells an administrator about a newer version, and leads to the update page", async () => {
    const shown = notice(await dashboard(admin, newer));
    assert.equal(shown === null, false);
    assert.equal(within(shown).getByRole("heading", { hidden }).textContent, "Panel version 8.0.5 is available");
    assert.match(shown.textContent, /This panel runs 8\.0\.4\. Hosted applications stay online; only this panel restarts\./);
    assert.equal(within(shown).getByRole("link", { name: "Update panel", hidden }).getAttribute("href"), "/admin/panel-update");
  });

  test("shows nobody else anything, and doesn't even ask", async () => {
    for (const user of [{ ...admin, is_admin: false }, null]) {
      ui.fixture.reads = [];
      assert.equal(notice(await dashboard(user, newer)) === null, true);
      assert.ok(!ui.fixture.reads.includes(NOTICE));
    }
  });

  for (const [why, answer] of [
    ["the panel is up to date", { ...newer, installed_version: "8.0.5", update_available: false }],
    ["the release server didn't answer", { ...newer, available_version: null, published_at: null, update_available: false }],
    ["the question itself failed", null],
  ]) {
    test(`stays quiet when ${why}`, async () => {
      const container = await dashboard(admin, answer);
      assert.equal(notice(container) === null, true);
      assert.ok(within(container).getByRole("heading", { level: 1, hidden }), "the rest of the dashboard is there");
    });
  }

  test("leaves a hidden version out, and announces the next one", async () => {
    document.cookie = "update_notice_hidden=8.0.5; path=/";
    assert.equal(notice(await dashboard(admin, newer)) === null, true);
    assert.equal(notice(await dashboard(admin, { ...newer, available_version: "8.0.6" })) === null, false);
  });
});

describe("the notice", () => {
  const show = (props = { installed: "8.0.4", available: "8.0.5" }, locale = "en") =>
    render(createElement(IntlProvider, { locale, messages: messagesFor(locale), timeZone: "UTC" }, createElement(ui.UpdateNotice, props)));

  test("is gone at once when hidden, and stays hidden on the next visit", async () => {
    show();
    fireEvent.click(screen.getByRole("button", { name: "Hide until the next version" }));
    assert.equal(screen.queryByRole("region") === null, true);
    assert.equal(notice(await dashboard(admin, newer)) === null, true);
  });

  test("names both versions in every language", () => {
    for (const locale of locales) {
      const { container, unmount } = show(undefined, locale);
      assert.match(container.textContent, /8\.0\.5/, locale);
      assert.match(container.textContent, /8\.0\.4/, locale);
      const texts = messagesFor(locale).panelUpdate.notice;
      for (const key of ["title", "installed", "hide"]) {
        assert.ok(texts[key], `${locale} ${key}`);
        if (locale !== "en") assert.notEqual(texts[key], en.panelUpdate.notice[key], `${locale} ${key} is not translated`);
      }
      unmount();
    }
  });
});

test("an answer without a clear yes is a no", () => {
  assert.equal(availableUpdateSchema.parse({}).update_available, false);
  assert.equal(availableUpdateSchema.parse({ update_available: "yes" }).update_available, false);
  assert.equal(availableUpdateSchema.parse(newer).update_available, true);
});
