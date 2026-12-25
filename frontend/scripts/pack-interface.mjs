// Makes the finished interface of a release (what it is: scripts/finished-interface.mjs).
//
//   node scripts/pack-interface.mjs           builds the committed frontend/, checks the result and writes ../interface.json
//   node scripts/pack-interface.mjs --push    also sends it to `origin`
//
// For the commit that sets VERSION: run it with --push, then commit interface.json together with VERSION.
// Without it nothing breaks, but every server builds the interface itself. Run it again to be sure: it
// says so when interface.json fits the code and `origin` has what it names.
import { spawn, spawnSync } from "node:child_process";
import fs from "node:fs";
import http from "node:http";
import os from "node:os";
import path from "node:path";
import { setTimeout as sleep } from "node:timers/promises";
import { brotliCompressSync, constants } from "node:zlib";
import { ARCHIVE, FRONTEND, MANIFEST, NOTE, SECRETS, git, isHere, lookUp, place, refOf } from "./finished-interface.mjs";

// Where the installer puts the panel. Stands in for the folder the interface was built in.
const INSTALLED_AT = "/var/www/panel/frontend";

const repo = path.dirname(FRONTEND);
const push = process.argv.includes("--push");
const work = fs.mkdtempSync(path.join(os.tmpdir(), "panel-interface-"));
const source = path.join(work, "source");
const out = path.join(work, "out");

const say = (text) => console.log(`pack: ${text}`);
const stop = (text) => {
  throw new Error(text);
};

function run(command, args, options = {}) {
  const result = spawnSync(command, args, { cwd: source, stdio: "inherit", maxBuffer: 1024 ** 3, ...options });
  if (result.status !== 0) stop(`${command} ${args.join(" ")} ended with ${result.signal ?? `exit code ${result.status}`}`);
  return result.stdout;
}

const filesIn = (dir) =>
  fs
    .readdirSync(dir, { recursive: true, withFileTypes: true })
    .filter((entry) => entry.isFile())
    .map((entry) => path.join(entry.parentPath, entry.name));

/** Replace `from` in every file below `out`; the files that had it. */
function replaceEverywhere(from, to) {
  const changed = [];
  for (const file of filesIn(out)) {
    const content = fs.readFileSync(file);
    if (!content.includes(from)) continue;
    fs.writeFileSync(file, content.toString("utf8").replaceAll(from, to));
    changed.push(path.relative(out, file));
  }
  return changed;
}

function build() {
  fs.mkdirSync(source);
  // The committed code only: no local settings, no unfinished work.
  const code = path.join(work, "code.tar");
  run("git", ["-C", repo, "archive", "--format=tar", `--output=${code}`, "HEAD:frontend"], { cwd: repo });
  run("tar", ["-x", "-f", code, "-C", source]);

  const env = Object.fromEntries(Object.entries(process.env).filter(([name]) => !name.startsWith("NEXT_")));
  env.NEXT_TELEMETRY_DISABLED = "1";
  run("npm", ["ci", "--no-audit", "--no-fund"], { env });
  run("npm", ["run", "build:source"], { env });
}

/** Next's own keys, by the name SECRETS gives them. */
function builtSecrets() {
  const read = (file) => JSON.parse(fs.readFileSync(path.join(out, "standalone/.next", file), "utf8"));
  const { previewModeId, previewModeSigningKey, previewModeEncryptionKey } = read("prerender-manifest.json").preview;
  const { encryptionKey } = read("server/server-reference-manifest.json");

  return {
    "@panel-preview-id@": previewModeId,
    "@panel-preview-signing-key@": previewModeSigningKey,
    "@panel-preview-encryption-key@": previewModeEncryptionKey,
    "@panel-server-actions-key@": encryptionKey,
  };
}

/** The licenses of the packages the interface is made with, which a finished copy has to bring along. */
function licenses() {
  const { packages } = JSON.parse(fs.readFileSync(path.join(source, "package-lock.json"), "utf8"));
  const texts = new Map();

  // `optional`: programs for one type of processor, which only the build uses.
  for (const [folder, { dev, optional, version, license }] of Object.entries(packages)) {
    const dir = path.join(source, folder);
    if (!folder || dev || optional || !fs.existsSync(dir)) continue;

    const name = `${folder.split("node_modules/").pop()} ${version}${license ? ` (${license})` : ""}`;
    const text = fs
      .readdirSync(dir)
      .filter((file) => /^(licen[cs]e|copying|notice)/i.test(file) && fs.statSync(path.join(dir, file)).isFile())
      .map((file) => fs.readFileSync(path.join(dir, file), "utf8").trim())
      .join("\n\n");
    texts.set(text, [...(texts.get(text) ?? []), name]);
  }

  // Not from npm: the fonts, which Next downloads for the build.
  const own = path.join(source, "licenses");
  for (const file of fs.readdirSync(own)) texts.set(fs.readFileSync(path.join(own, file), "utf8").trim(), [path.parse(file).name]);

  return [...texts]
    .map(([text, names]) => `${names.join("\n")}\n\n${text || "(no license file in the package)"}\n`)
    .join(`\n${"-".repeat(80)}\n\n`);
}

function assemble() {
  const built = path.join(source, ".next");
  fs.mkdirSync(out);
  for (const part of ["BUILD_ID", "static", "standalone"]) {
    fs.cpSync(path.join(built, part), path.join(out, part), { recursive: true, verbatimSymlinks: true });
  }
  // The service copies both in when it starts (ExecStartPre in install.sh).
  for (const part of ["public", ".next/static"]) fs.rmSync(path.join(out, "standalone", part), { recursive: true, force: true });

  const secretsIn = new Set();
  for (const [name, value] of Object.entries(builtSecrets())) {
    if (!(name in SECRETS) || !value) stop(`Next's build has no value for ${name}`);
    const files = replaceEverywhere(value, name);
    if (files.length === 0) stop(`${name} is in no file`);
    files.forEach((file) => secretsIn.add(file));
  }
  replaceEverywhere(source, INSTALLED_AT);

  fs.writeFileSync(path.join(out, NOTE), `${JSON.stringify({ secretsIn: [...secretsIn].sort() }, null, 2)}\n`);
  fs.writeFileSync(path.join(out, "THIRD-PARTY-LICENSES.txt"), licenses());
}

function check() {
  for (const file of filesIn(out)) {
    const name = path.relative(out, file);
    if (/\.(node|dylib)$|\.so(\.|$)/.test(path.basename(file))) stop(`${name} only runs on this type of processor`);
    if (/^\.env/.test(path.basename(file))) stop(`${name} would bring settings from this machine`);
    const content = fs.readFileSync(file);
    for (const trace of [work, os.homedir(), os.hostname()]) {
      if (trace.length > 3 && content.includes(trace)) stop(`${name} contains "${trace}" from this machine`);
    }
  }
}

function commit(sourceTree) {
  // The same archive for the same files, whoever makes it. The web server has to be able to read them.
  const same = ["--sort=name", "--mtime=@0", "--owner=0", "--group=0", "--numeric-owner", "--mode=u=rwX,go=rX"];
  const tar = run("tar", [...same, "-c", "-C", out, "."], { stdio: ["ignore", "pipe", "inherit"] });
  const archive = path.join(work, ARCHIVE);
  fs.writeFileSync(
    archive,
    brotliCompressSync(tar, {
      params: {
        [constants.BROTLI_PARAM_QUALITY]: constants.BROTLI_MAX_QUALITY,
        [constants.BROTLI_PARAM_LGWIN]: constants.BROTLI_MAX_WINDOW_BITS,
        [constants.BROTLI_PARAM_SIZE_HINT]: tar.length,
      },
    }),
  );

  const ask = (args, input) => {
    const result = git(repo, args, { input });
    if (result.status !== 0) stop(`git ${args[0]}: ${result.stderr}`);
    return result.stdout.trim();
  };
  const about = [
    "The interface of the panel, built from the frontend/ folder of the release.",
    "",
    "Servers install it instead of building it themselves: frontend/scripts/finished-interface.mjs.",
    `Unpack it: node -e 'process.stdin.pipe(zlib.createBrotliDecompress()).pipe(process.stdout)' < ${ARCHIVE} | tar -t`,
    "",
  ].join("\n");
  const tree = ask(["mktree"], [
    `100644 blob ${ask(["hash-object", "-w", "--stdin"], about)}\tREADME.txt`,
    `100644 blob ${ask(["hash-object", "-w", archive])}\t${ARCHIVE}`,
    "",
  ].join("\n"));
  const id = ask(["commit-tree", tree, "-m", `The finished interface for frontend/ ${sourceTree}`]);
  ask(["update-ref", refOf(id), id]);

  say(`${(tar.length / 1e6).toFixed(0)} MB, packed ${(fs.statSync(archive).size / 1e6).toFixed(1)} MB`);
  return id;
}

const listening = (server) => new Promise((resolve) => server.listen(0, "127.0.0.1", () => resolve(server.address().port)));

/** Install it the way a server does, start it, and open the sign-in page. */
async function tryIt(id) {
  const server = path.join(work, "server");
  fs.mkdirSync(server);

  const answers = { "/api/branding": { branding: {} }, "/api/basic-info": { basic_info: { registration_open: false } } };
  const api = http.createServer((request, response) => {
    const answer = answers[request.url.split("?")[0]];
    response.writeHead(answer ? 200 : 401, { "Content-Type": "application/json" }).end(JSON.stringify(answer ?? { message: "Unauthenticated." }));
  });
  let running;

  try {
    const address = `http://127.0.0.1:${await listening(api)}`;
    const free = http.createServer();
    const port = await listening(free);
    await new Promise((resolve) => free.close(resolve));

    fs.writeFileSync(path.join(server, ".env.production"), `NEXT_PUBLIC_API_URL=${address}\nNEXT_PUBLIC_APP_URL=http://127.0.0.1:${port}\n`);
    await place({ repo, commit: id, frontend: server });

    const hidden = filesIn(path.join(server, ".next/static")).filter((file) => !(fs.statSync(file).mode & 0o004) || !(fs.statSync(path.dirname(file)).mode & 0o001));
    if (hidden.length > 0) stop(`the web server can't read ${hidden[0]}`);

    const env = { PATH: process.env.PATH, PORT: String(port), HOSTNAME: "127.0.0.1", NODE_ENV: "production" };
    running = spawn(process.execPath, [path.join(server, ".next/standalone/server.js")], { cwd: server, env, stdio: ["ignore", "inherit", "inherit"] });

    let page;
    for (let i = 0; i < 100 && !page; i += 1) {
      await sleep(100);
      page = await fetch(`http://127.0.0.1:${port}/login`).catch(() => null);
    }
    if (page?.status !== 200) stop(`the sign-in page answers ${page?.status ?? "nothing"}`);

    const html = await page.text();
    if (!html.includes(`data-api-url="${address}"`)) stop("the page does not carry the API's address");
    if (/@panel-[a-z-]+@/.test(html)) stop("the page shows a placeholder");
    const assets = [...new Set(html.match(/\/_next\/static\/[^"'\\ ]+/g))];
    const gone = assets.filter((asset) => !fs.existsSync(path.join(server, ".next", decodeURI(asset.slice("/_next/".length)))));
    if (assets.length === 0 || gone.length > 0) stop(`files of the page are missing: ${gone.join(", ") || "all"}`);
    say(`it starts, and the sign-in page has all its ${assets.length} files`);
  } finally {
    running?.kill();
    api.close();
  }
}

/** The commit interface.json names, when it fits the code and is to be had. */
function existing() {
  const { commit } = lookUp({ repo, frontend: work });
  if (!commit) return {};
  const published = git(repo, ["ls-remote", "origin", refOf(commit)]).stdout?.startsWith(commit) ?? false;
  return published || isHere(repo, commit) ? { id: commit, published } : {};
}

try {
  const sourceTree = git(repo, ["rev-parse", "HEAD:frontend"]).stdout.trim();
  if (git(repo, ["status", "--porcelain", "--", "frontend"]).stdout.trim()) say("note: frontend/ has uncommitted changes, they are not in it");

  let { id, published } = existing();
  if (id) {
    say(`${MANIFEST} fits this code`);
  } else {
    build();
    assemble();
    check();
    id = commit(sourceTree);
    await tryIt(id);
    fs.writeFileSync(path.join(repo, MANIFEST), `${JSON.stringify({ source: sourceTree, commit: id }, null, 2)}\n`);
    say(`${MANIFEST} is written, commit it with VERSION`);
  }

  if (published) say("origin has it");
  else if (push) run("git", ["-C", repo, "push", "origin", `${id}:${refOf(id)}`], { cwd: repo });
  else say(`not sent yet: git push origin ${id}:${refOf(id)}`);
} catch (error) {
  console.error(`pack: ${error.message}`);
  process.exitCode = 1;
} finally {
  fs.rmSync(work, { recursive: true, force: true });
}
