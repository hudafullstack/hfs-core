import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { afterEach, before, test } from "node:test";
import { installDom, loadComponent } from "./support/dom.mjs";

installDom();
const { createElement } = await import("react");
const { cleanup, render, screen } = await import("@testing-library/react");
const { IntlProvider } = await import("use-intl");
const messages = JSON.parse(readFileSync("messages/en.json", "utf8"));

let RebootRequiredBanner;
before(async () => {
  const stubs = "tests/support/reboot-banner-stubs.jsx";
  ({ RebootRequiredBanner } = await loadComponent("components/sections/reboot-required-banner.jsx", {
    "@/components/ui/app-link": stubs,
    "@/components/sections/server-restart-overlay": stubs,
    "@/lib/api/settings": stubs,
    sonner: "tests/support/sonner-stub.js",
  }));
});
afterEach(cleanup);

const show = (canManage) =>
  render(createElement(IntlProvider, { locale: "en", messages, timeZone: "UTC" }, createElement(RebootRequiredBanner, { canManage })));

// It is on every page while a restart is due. Loading its link beforehand ran apt's update check twice
// per page view: on a new server with one CPU that kept all of the panel's PHP processes busy for minutes.
test("the restart bar doesn't load the settings page before somebody asks for it", () => {
  show(true);
  const link = screen.getByRole("link", { name: messages.rebootBanner.options });
  assert.equal(link.getAttribute("href"), "/settings/maintenance");
  assert.equal(link.dataset.prefetch, "false");
});

test("somebody who may not restart the server gets no link", () => {
  show(false);
  assert.ok(screen.getByText(messages.rebootBanner.message));
  assert.equal(screen.queryByRole("link") === null, true);
});
