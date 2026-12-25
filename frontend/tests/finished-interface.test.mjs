import test, { describe, before, after, beforeEach } from "node:test";
import assert from "node:assert/strict";
import { execFile, execFileSync, spawnSync } from "node:child_process";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { promisify } from "node:util";
import { brotliCompressSync, constants } from "node:zlib";
import { ARCHIVE, NOTE, SECRETS, git, installFinished, lookUp, refOf } from "../scripts/finished-interface.mjs";

const PLACEHOLDER = /@panel-[a-z-]+@/;
const quiet = { stdio: ["pipe", "pipe", "ignore"], encoding: "utf8" };

let base, official, server, frontend;
const said = [];

const run = (dir, ...args) => execFileSync("git", ["-C", dir, "-c", "user.name=T", "-c", "user.email=t@example.test", ...args], quiet).trim();
const write = (dir, files) => {
  for (const [name, content] of Object.entries(files)) {
    fs.mkdirSync(path.dirname(path.join(dir, name)), { recursive: true });
    fs.writeFileSync(path.join(dir, name), content);
  }
};
const served = () => fs.readFileSync(path.join(frontend, ".next/standalone/server.js"), "utf8");
const exists = (name) => fs.existsSync(path.join(frontend, name));
/** What is in frontend/ besides the code: .next, and nothing a run has left behind. */
const made = () => [
  ...fs.readdirSync(frontend).filter((name) => name.startsWith(".next")),
  ...(exists(".cache") ? fs.readdirSync(path.join(frontend, ".cache")) : []),
];

/** What a finished interface looks like, small. */
const interfaceFiles = (extra = {}) => ({
  BUILD_ID: "build-1",
  "static/chunks/a.js": "a",
  "standalone/server.js": "the finished one",
  "standalone/node_modules/next/package.json": "{}",
  "standalone/.next/prerender-manifest.json": '{"preview":{"previewModeId":"@panel-preview-id@","previewModeSigningKey":"@panel-preview-signing-key@","previewModeEncryptionKey":"@panel-preview-encryption-key@"}}',
  "standalone/.next/server/server-reference-manifest.json": '{"encryptionKey":"@panel-server-actions-key@"}',
  [NOTE]: JSON.stringify({ secretsIn: ["standalone/.next/prerender-manifest.json", "standalone/.next/server/server-reference-manifest.json"] }),
  ...extra,
});

/** Put an interface into `repo`, the way pack-interface.mjs does. `cut` keeps only its first bytes. */
function publish(repo, files, { cut, beside = "" } = {}) {
  const dir = fs.mkdtempSync(path.join(base, "files-"));
  write(dir, files);
  const tar = execFileSync("tar", ["-c", "--mtime=@0", "-C", dir, "."]);
  const packed = brotliCompressSync(tar, { params: { [constants.BROTLI_PARAM_QUALITY]: 1 } });
  const file = path.join(dir, "..", "packed");
  fs.writeFileSync(file, cut ? packed.subarray(0, cut) : packed);

  const tree = execFileSync("git", ["-C", repo, "mktree"], { ...quiet, input: `${beside}100644 blob ${run(repo, "hash-object", "-w", file)}\t${ARCHIVE}\n` }).trim();
  const commit = run(repo, "commit-tree", tree, "-m", "interface");
  run(repo, "update-ref", refOf(commit), commit);
  return commit;
}

/** A release: the code of frontend/ as it is now, and interface.json for it. */
function release(commit, tag, more = {}) {
  run(official, "add", "-A");
  run(official, "commit", "-q", "--allow-empty", "-m", "code");
  write(official, { "interface.json": JSON.stringify({ source: run(official, "rev-parse", "HEAD:frontend"), commit, ...more }) });
  run(official, "add", "-A");
  run(official, "commit", "-q", "-m", tag);
  run(official, "tag", tag);
}

/** A server, installed the way install.sh does it. */
function install(from = official) {
  server = fs.mkdtempSync(path.join(base, "server-"));
  frontend = path.join(server, "frontend");
  execFileSync("git", ["clone", "-q", "--depth", "1", `file://${from}`, server], quiet);
  write(server, { "frontend/.env.production": "NEXT_PUBLIC_API_URL=https://api.example.test\n" });
}

before(() => {
  base = fs.mkdtempSync(path.join(os.tmpdir(), "finished-"));
});
after(() => fs.rmSync(base, { recursive: true, force: true }));

beforeEach((t) => {
  said.length = 0;
  t.mock?.method(console, "log", (line) => said.push(line));
  official = fs.mkdtempSync(path.join(base, "official-"));
  run(official, "init", "-q", "-b", "stable");
  write(official, { "frontend/app/page.js": "one", "frontend/.gitignore": fs.readFileSync(".gitignore", "utf8"), VERSION: "1.0.0" });
});

const there = (options) => installFinished({ repo: server, frontend, repository: `file://${official}`, wait: 1, ...options });

describe("a server with the code of a release", () => {
  test("gets the finished interface, with nothing built", async () => {
    release(publish(official, interfaceFiles()), "v1.0.0");
    install();

    assert.equal(await there(), true, said.join("\n"));
    assert.equal(served(), "the finished one");
    assert.equal(fs.readFileSync(path.join(frontend, ".next/static/chunks/a.js"), "utf8"), "a");
    // The web server reads the files itself, and the doctor compares their age with the code's.
    assert.equal(fs.statSync(path.join(frontend, ".next/static/chunks/a.js")).mode & 0o444, 0o444);
    assert.ok(Date.now() - fs.statSync(path.join(frontend, ".next/BUILD_ID")).mtimeMs < 60_000);
    // Nothing for the updater to call a local change.
    assert.equal(run(server, "status", "--porcelain"), "");
  });

  test("reads the address from its own settings, also after they change", async () => {
    release(publish(official, interfaceFiles()), "v1.0.0");
    install();
    await there();

    const settings = path.join(frontend, ".next/standalone/.env.production");
    assert.match(fs.readFileSync(settings, "utf8"), /api\.example\.test/);
    fs.writeFileSync(path.join(frontend, ".env.production"), "NEXT_PUBLIC_API_URL=https://api.other.test\n");
    assert.match(fs.readFileSync(settings, "utf8"), /api\.other\.test/);
  });

  test("reads every settings file a build would have read, and none that isn't there", async () => {
    release(publish(official, interfaceFiles()), "v1.0.0");
    install();
    fs.renameSync(path.join(frontend, ".env.production"), path.join(frontend, ".env.production.local"));
    await there();

    const settings = fs.readdirSync(path.join(frontend, ".next/standalone")).filter((name) => name.startsWith(".env"));
    assert.deepEqual(settings, [".env.production.local"]);
    assert.match(fs.readFileSync(path.join(frontend, ".next/standalone/.env.production.local"), "utf8"), /api\.example\.test/);
  });

  test("makes its own keys, never the same as another server", async () => {
    release(publish(official, interfaceFiles()), "v1.0.0");
    const keys = [];
    for (let i = 0; i < 2; i += 1) {
      install();
      await there();
      const { preview } = JSON.parse(fs.readFileSync(path.join(frontend, ".next/standalone/.next/prerender-manifest.json"), "utf8"));
      const { encryptionKey } = JSON.parse(fs.readFileSync(path.join(frontend, ".next/standalone/.next/server/server-reference-manifest.json"), "utf8"));
      assert.match(preview.previewModeId, /^[0-9a-f]{32}$/);
      assert.match(preview.previewModeSigningKey, /^[0-9a-f]{64}$/);
      assert.match(preview.previewModeEncryptionKey, /^[0-9a-f]{64}$/);
      assert.equal(Buffer.from(encryptionKey, "base64").length, 32);
      keys.push(...Object.values(preview), encryptionKey);
    }
    assert.equal(new Set(keys).size, 8);
  });

  test("leaves nothing in the repository, and downloads it again when it is asked again", async () => {
    // As in every real one: a README beside the archive.
    const readme = run(official, "hash-object", "-w", "frontend/app/page.js");
    const commit = publish(official, interfaceFiles(), { beside: `100644 blob ${readme}\tREADME.md\n` });
    release(commit, "v1.0.0");
    install();
    const size = () => fs.readdirSync(path.join(server, ".git/objects"), { recursive: true }).length;
    const before = size();

    for (let i = 0; i < 3; i += 1) {
      assert.equal(await there(), true, said.join("\n"));
      assert.notEqual(git(server, ["cat-file", "-e", commit]).status, 0, "6 MB for every release otherwise");
    }
    // The empty folders git made for them are still there.
    assert.ok(size() - before <= 4, `${size() - before} more`);
    assert.equal(run(server, "fsck", "--no-dangling"), "");
  });

  test("keeps them where they are made", async () => {
    const commit = publish(official, interfaceFiles());
    const other = publish(official, interfaceFiles({ BUILD_ID: "another" }));
    release(commit, "v1.0.0");
    run(official, "update-ref", "-d", refOf(commit));

    assert.equal(await installFinished({ repo: official, frontend: fs.mkdtempSync(path.join(base, "own-")), repository: "none" }), true, said.join("\n"));
    for (const kept of [commit, other]) assert.equal(git(official, ["cat-file", "-e", `${kept}:${ARCHIVE}`]).status, 0);
  });

  test("keeps the interface it has when the disk does not take the new one", async (t) => {
    release(publish(official, interfaceFiles()), "v1.0.0");
    install();
    write(frontend, { ".next/standalone/server.js": "the old one" });
    write(base, { "bin/sync": "#!/bin/sh\nexit 1\n" });
    fs.chmodSync(path.join(base, "bin/sync"), 0o755);
    const { PATH } = process.env;
    t.after(() => (process.env.PATH = PATH));
    process.env.PATH = `${path.join(base, "bin")}:${PATH}`;

    assert.equal(await there(), false);
    assert.equal(served(), "the old one");
    assert.deepEqual(made(), [".next"]);
  });

  test("replaces the interface it has, and leaves nothing beside it", async () => {
    release(publish(official, interfaceFiles()), "v1.0.0");
    install();
    write(frontend, { ".next/standalone/server.js": "the old one", ".next/standalone/gone.js": "x" });

    assert.equal(await there(), true);
    assert.equal(served(), "the finished one");
    assert.equal(exists(".next/standalone/gone.js"), false);
    assert.deepEqual(made(), [".next"]);
  });

  test("clears away what a killed run has left, but not what another one is working on", async () => {
    release(publish(official, interfaceFiles()), "v1.0.0");
    install();
    write(frontend, { ".cache/interface-old/new/half": "x", ".cache/interface-now/new/half": "x", ".cache/not-ours/file": "x" });
    const long = Date.now() / 1000 - 2 * 3600;
    for (const name of ["interface-old", "not-ours"]) fs.utimesSync(path.join(frontend, ".cache", name), long, long);

    assert.equal(await there(), true);
    assert.deepEqual(fs.readdirSync(path.join(frontend, ".cache")).sort(), ["interface-now", "not-ours"]);
    // Neither blocks an update as a change of the server's own, in the releases before this one either.
    assert.equal(run(server, "status", "--porcelain"), "");
  });

  test("ends up whole when several runs are at it", async () => {
    for (const name of ["finished-interface.mjs"]) write(official, { [`frontend/scripts/${name}`]: fs.readFileSync(`scripts/${name}`, "utf8") });
    release(publish(official, interfaceFiles()), "v1.0.0");
    install();
    write(frontend, { ".next/standalone/server.js": "the old one" });

    const go = () => promisify(execFile)(process.execPath, [path.join(frontend, "scripts/finished-interface.mjs"), "install"]);
    const results = await Promise.all(Array.from({ length: 8 }, go));
    for (const { stdout } of results) assert.match(stdout, /the finished one is installed/);
    assert.equal(served(), "the finished one");
    for (const name of ["prerender-manifest.json", "server/server-reference-manifest.json"]) {
      assert.doesNotMatch(fs.readFileSync(path.join(frontend, ".next/standalone/.next", name), "utf8"), PLACEHOLDER);
    }
    assert.deepEqual(made(), [".next"]);
  });

  test("keeps the interface it has when the new one can't be moved into place", async (t) => {
    release(publish(official, interfaceFiles()), "v1.0.0");
    install();
    write(frontend, { ".next/standalone/server.js": "the old one" });
    const rename = fs.renameSync;
    t.mock.method(fs, "renameSync", (from, to) => {
      if (path.basename(from) === "new") throw new Error("ENOSPC");
      rename(from, to);
    });

    assert.equal(await there(), false);
    assert.equal(served(), "the old one");
    assert.deepEqual(made(), [".next"]);
  });

  test("finds it in the panel's own repository when its origin is a fork", async () => {
    release(publish(official, interfaceFiles()), "v1.0.0");
    const fork = fs.mkdtempSync(path.join(base, "fork-"));
    execFileSync("git", ["clone", "-q", "--bare", `file://${official}`, fork], quiet);
    install(fork);

    assert.equal(run(fork, "for-each-ref", "refs/interface"), "", "a fork does not have it");
    assert.equal(await there(), true, said.join("\n"));
  });

  test("can download it first and install it without a network", async () => {
    release(publish(official, interfaceFiles()), "v1.0.0");
    install();
    write(official, { "frontend/app/page.js": "two" });
    release(publish(official, interfaceFiles({ "standalone/server.js": "the next one" })), "v1.1.0");

    // What the updater does while the panel is still up.
    run(server, "fetch", "-q", "origin", "refs/tags/v1.1.0:refs/tags/v1.1.0");
    assert.equal(await there({ rev: "v1.1.0", only: "fetch" }), true, said.join("\n"));
    assert.equal(exists(".next"), false, "only downloaded");

    run(server, "checkout", "-q", "--force", "v1.1.0");
    fs.renameSync(official, `${official}-gone`);
    assert.equal(await there(), true, said.join("\n"));
    assert.equal(served(), "the next one");
  });

  test("puts it into a folder outside the repository (release directories)", async () => {
    release(publish(official, interfaceFiles()), "v1.0.0");
    install();
    run(server, "fetch", "-q", "origin", "refs/tags/v1.0.0:refs/tags/v1.0.0");
    const elsewhere = fs.mkdtempSync(path.join(base, "release-"));

    assert.equal(await installFinished({ repo: server, rev: "v1.0.0", frontend: elsewhere }), true, said.join("\n"));
    assert.equal(fs.readFileSync(path.join(elsewhere, ".next/standalone/server.js"), "utf8"), "the finished one");
  });
});

describe("a server that has to build it", () => {
  const stays = async (reason) => {
    write(frontend, { ".next/standalone/server.js": "the old one" });
    assert.equal(await there(), false);
    assert.match(said.join("\n"), reason);
    assert.equal(served(), "the old one", "the running interface is untouched");
    assert.deepEqual(made(), [".next"]);
  };

  test("when the code is newer than the last finished interface", async () => {
    release(publish(official, interfaceFiles()), "v1.0.0");
    write(official, { "frontend/app/page.js": "two" });
    run(official, "commit", "-qam", "work on the interface");
    install();
    await stays(/not the one it was made from/);
  });

  test("but not when only something else is newer", async () => {
    release(publish(official, interfaceFiles()), "v1.0.0");
    write(official, { "backend/a.php": "two" });
    run(official, "add", "-A");
    run(official, "commit", "-qm", "work on the backend");
    install();
    assert.equal(await there(), true, said.join("\n"));
  });

  test("when somebody changed the interface on the server", async () => {
    release(publish(official, interfaceFiles()), "v1.0.0");
    install();
    write(frontend, { "app/page.js": "mine" });
    await stays(/changes of its own/);
    run(server, "checkout", "-q", "--force", "HEAD");
    write(frontend, { "app/new.js": "mine" });
    await stays(/changes of its own/);
  });

  test("when there is no interface.json, or it names no commit", async () => {
    run(official, "add", "-A");
    run(official, "commit", "-qm", "before finished interfaces");
    install();
    await stays(/there is no interface\.json/);

    release("--upload-pack=touch /tmp/x", "v1.0.0");
    install();
    await stays(/names no commit/);
  });

  test("when interface.json names a commit that only somebody else has", async () => {
    // A change to this one file must not be enough to make servers run another build.
    const stranger = fs.mkdtempSync(path.join(base, "stranger-"));
    run(stranger, "init", "-q");
    release(publish(stranger, interfaceFiles()), "v1.0.0", { repository: `file://${stranger}` });
    install();
    await stays(/could not be downloaded/);
  });

  test("when a value for one of the placeholders is missing", async () => {
    release(publish(official, interfaceFiles({ "standalone/.next/server/server-reference-manifest.json": '{"encryptionKey":"@panel-something-new@"}' })), "v1.0.0");
    install();
    await stays(/placeholder without a value/);
  });

  test("when it cannot be downloaded", async () => {
    release("a".repeat(40), "v1.0.0");
    install();
    await stays(/could not be downloaded/);
  });

  test("when the time for the download is over", async () => {
    release(publish(official, interfaceFiles()), "v1.0.0");
    install();
    assert.equal(await there({ minutes: 1e-9 }), false);
    assert.match(said.join("\n"), /could not be downloaded/);
  });

  test("when what arrived is not whole", async () => {
    release(publish(official, interfaceFiles(), { cut: 60 }), "v1.0.0");
    install();
    await stays(/could not be installed/);

    const { "standalone/server.js": _missing, ...rest } = interfaceFiles();
    write(official, { "frontend/app/page.js": "two" });
    release(publish(official, rest), "v1.1.0");
    install();
    await stays(/standalone\/server\.js is missing/);
  });
});

test("what an update keeps beside .next is not a local change", () => {
  // `.next.panel-previous` lies there while the finished interface is looked up.
  assert.match(fs.readFileSync(".gitignore", "utf8"), /^\/\.next\.\*\/$/m);
});

describe("npm run build", () => {
  /** A copy of the two scripts with an npm that only writes down what it is asked. */
  function build(files) {
    const dir = fs.mkdtempSync(path.join(base, "build-"));
    for (const name of ["build.mjs", "finished-interface.mjs"]) {
      write(dir, { [`frontend/scripts/${name}`]: fs.readFileSync(`scripts/${name}`, "utf8") });
    }
    write(dir, { "bin/npm": `#!/bin/sh\necho "$@" >> "${dir}/asked"\nexit \${NPM_ANSWER:-0}\n`, ...files });
    fs.chmodSync(path.join(dir, "bin/npm"), 0o755);

    return (env = {}) => {
      const result = spawnSync(process.execPath, ["frontend/scripts/build.mjs"], {
        cwd: dir,
        encoding: "utf8",
        env: { PATH: `${dir}/bin:${process.env.PATH}`, ...env },
      });
      const asked = path.join(dir, "asked");
      return { code: result.status, out: result.stdout, asked: fs.existsSync(asked) ? fs.readFileSync(asked, "utf8").trim().split("\n") : [], dir };
    };
  }

  const ownNode = `PANEL_NODE_BIN_DIR=${path.dirname(process.execPath)}\n`;

  test("is a real build for a developer, whatever settings are there", () => {
    const example = fs.readFileSync("../backend/.env.example", "utf8");
    for (const settings of [{}, { "backend/.env": example }, { "backend/.env": example, "frontend/.env.production": "" }]) {
      const { code, asked, out } = build({ "frontend/node_modules/next/package.json": "{}", ...settings })();
      assert.equal(code, 0);
      assert.deepEqual(asked, ["run build:source"]);
      assert.doesNotMatch(out, /finished/);
    }
  });

  test("builds on a server without a finished interface, and gets the packages it needs", () => {
    const { asked, out } = build({ "backend/.env": ownNode })();
    assert.deepEqual(asked, ["ci --no-audit --no-fund", "run build:source"]);
    assert.match(out, /no finished one for this code/);
  });

  test("passes a failed build on", () => {
    const { code, asked } = build({ "frontend/node_modules/next/package.json": "{}" })({ NPM_ANSWER: "3" });
    assert.equal(code, 3);
    assert.deepEqual(asked, ["run build:source"]);
  });

  test("builds nothing when the finished interface is there, as the updaters up to v8.0.3 call it", () => {
    for (const name of ["build.mjs", "finished-interface.mjs"]) write(official, { [`frontend/scripts/${name}`]: fs.readFileSync(`scripts/${name}`, "utf8") });
    release(publish(official, interfaceFiles()), "v1.0.0");
    install();
    write(server, { "backend/.env": ownNode, "frontend/node_modules/next/package.json": "{}" });
    const npm = path.join(base, "no-npm");
    write(npm, { npm: "#!/bin/sh\necho called; exit 9\n" });
    fs.chmodSync(path.join(npm, "npm"), 0o755);

    const result = spawnSync(process.execPath, [path.join(frontend, "scripts/build.mjs")], { encoding: "utf8", env: { PATH: `${npm}:${process.env.PATH}` } });
    assert.equal(result.status, 0, result.stdout + result.stderr);
    assert.match(result.stdout, /the finished one is installed/);
    assert.equal(served(), "the finished one");
    // Their `npm ci` has just brought 750 MB that nobody needs now.
    assert.equal(exists("node_modules"), false);
  });
});

describe("the release", () => {
  // Against its parent: in a clone of one commit, every file looks new.
  const setsVersion = () => git("..", ["diff", "--name-only", "HEAD^", "HEAD", "--", "VERSION"]).stdout?.trim() === "VERSION";

  test("brings an interface made from its own code", (t) => {
    if (!setsVersion()) return t.skip("not a release commit");
    const { reason } = lookUp({ repo: path.resolve("..") });
    assert.equal(reason, undefined, "run `node scripts/pack-interface.mjs --push` and commit interface.json with VERSION");
  });

  test("every placeholder has a value of its own", () => {
    for (const [name, make] of Object.entries(SECRETS)) {
      assert.match(name, PLACEHOLDER);
      assert.notEqual(make(), make());
    }
  });
});
