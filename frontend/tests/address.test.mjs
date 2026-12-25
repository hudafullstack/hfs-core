import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { apiUrl, panelUrl } from "../lib/api/address.js";

// One finished interface serves every server, so no address may be part of it.

test("the server reads both addresses when it needs them, not when it was built", (t) => {
  const { NEXT_PUBLIC_API_URL: api, NEXT_PUBLIC_APP_URL: app } = process.env;
  t.after(() => Object.assign(process.env, { NEXT_PUBLIC_API_URL: api ?? "", NEXT_PUBLIC_APP_URL: app ?? "" }));

  for (const name of ["one", "two"]) {
    process.env.NEXT_PUBLIC_API_URL = `https://api.${name}.test`;
    process.env.NEXT_PUBLIC_APP_URL = `https://panel.${name}.test`;
    assert.equal(apiUrl(), `https://api.${name}.test`);
    assert.equal(panelUrl(), `https://panel.${name}.test`);
  }
});

test("the browser reads the API's from the page, and keeps it when the page is replaced", (t) => {
  t.after(() => delete globalThis.document);
  globalThis.document = { documentElement: { dataset: { apiUrl: "https://api.page.test" } } };
  assert.equal(apiUrl(), "https://api.page.test");
  globalThis.document = { documentElement: { dataset: {} } };
  assert.equal(apiUrl(), "https://api.page.test");
});

test("the page carries it", () => {
  assert.match(fs.readFileSync("app/layout.jsx", "utf8"), /<html[^>]*data-api-url=\{apiUrl\(\)\}/s);
});

test("nothing else asks for an address that a build would write into it", () => {
  const found = [];
  for (const dir of ["app", "components", "hooks", "i18n", "lib"]) {
    for (const file of fs.readdirSync(dir, { recursive: true })) {
      const name = path.join(dir, file);
      if (!/\.(js|jsx|mjs)$/.test(name) || name === path.join("lib", "api", "address.js")) continue;
      if (/NEXT_PUBLIC_(API|APP)_URL/.test(fs.readFileSync(name, "utf8"))) found.push(name);
    }
  }
  assert.deepEqual(found, [], "use apiUrl() or panelUrl() from lib/api/address.js");
});
