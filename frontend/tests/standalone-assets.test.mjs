import test from "node:test";
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";

const pkg = JSON.parse(fs.readFileSync("package.json", "utf8"));
const config = fs.readFileSync("next.config.mjs", "utf8");

test("a standalone build copies public/ and .next/static into itself", () => {
  // Next.js omits both asset directories from standalone builds by default.
  assert.match(config, /output:\s*['"]standalone['"]/, "the premise of this test");
  // npm skips postbuild hooks when --ignore-scripts is set.
  assert.match(
    pkg.scripts?.["build:source"] ?? "",
    /next build && node scripts\/copy-standalone-assets\.mjs/,
    "the copy must be part of the build command, not a skippable hook",
  );
  assert.equal(pkg.scripts?.postbuild, undefined, "one mechanism, not two");
  assert.equal(fs.existsSync("scripts/copy-standalone-assets.mjs"), true);
});

test("the copy replaces rather than merges", () => {
  // Merging would keep assets deleted since the previous build.
  const script = fs.readFileSync("scripts/copy-standalone-assets.mjs", "utf8");
  assert.match(script, /rmSync\(to, \{ recursive: true, force: true \}\)/);
});

test("it is a no-op when there is no standalone build", () => {
  const script = fs.readFileSync("scripts/copy-standalone-assets.mjs", "utf8");
  assert.match(script, /existsSync\(standalone\)/);
  assert.match(script, /process\.exit\(0\)/);
});

test("the standalone server finds the settings a build has read", (t) => {
  // Next.js copies only .env and .env.production, and developers have .env.local.
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "standalone-"));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  fs.mkdirSync(path.join(dir, "scripts"));
  for (const name of ["copy-standalone-assets.mjs", "finished-interface.mjs"]) fs.copyFileSync(`scripts/${name}`, path.join(dir, "scripts", name));
  fs.mkdirSync(path.join(dir, ".next/standalone"), { recursive: true });
  fs.writeFileSync(path.join(dir, ".next/standalone/.env.production"), "a copy made by Next.js");
  fs.writeFileSync(path.join(dir, ".env.production"), "one");
  fs.writeFileSync(path.join(dir, ".env.local"), "two");

  execFileSync(process.execPath, [path.join(dir, "scripts/copy-standalone-assets.mjs")], { stdio: "ignore" });
  const read = (name) => fs.readFileSync(path.join(dir, ".next/standalone", name), "utf8");

  fs.writeFileSync(path.join(dir, ".env.production"), "changed later");
  assert.equal(read(".env.production"), "changed later");
  assert.equal(read(".env.local"), "two");
  assert.equal(fs.existsSync(path.join(dir, ".next/standalone/.env")), false);
});
