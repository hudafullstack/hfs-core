// The finished interface of a release.
//
// A release brings its interface ready-made. Building it on the server took up to 4.5 GB of memory and
// many minutes, for the same result on every server. ../interface.json names the code it was made
// from (the git tree of frontend/) and the commit that holds it, kept under refs/interface/ in the
// same repository. scripts/pack-interface.mjs makes both.
//
//   node scripts/finished-interface.mjs install    puts it into .next
//   node scripts/finished-interface.mjs fetch      only downloads it; install then needs no network
//       --repo=DIR    the panel's repository (default: the folder above frontend/)
//       --rev=REV     the release (default: HEAD)
//       --minutes=N   how long a download may take altogether (default: 10)
//
// Exit code 0: done. 1: there is none for this code, or it can't be had; the caller builds instead.
// It needs no packages, so it works without `npm ci`.
//
// Updates run code of two releases, so later ones have to keep what earlier ones call by name:
//   up to v8.0.3   `npm ci`, `npm run build`, `artisan panel:frontend-unit`
//   after it       this file with `fetch --rev=` and `install --minutes=`, `npm run build:source`, and an
//                  answer below 500 from /api/ping while the panel is in maintenance
// and for the download itself: interface.json {source, commit}, refs/interface/<commit> and ARCHIVE.
import { spawn, spawnSync } from "node:child_process";
import { randomBytes } from "node:crypto";
import fs from "node:fs";
import path from "node:path";
import { pipeline } from "node:stream/promises";
import { setTimeout as sleep } from "node:timers/promises";
import { fileURLToPath } from "node:url";
import { createBrotliDecompress } from "node:zlib";

export const FRONTEND = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
export const MANIFEST = "interface.json";
export const ARCHIVE = "interface.tar.br";
export const NOTE = "finished.json";
export const refOf = (commit) => `refs/interface/${commit}`;

// Where finished interfaces are published. Not a field of interface.json, or a change to that one file
// could make every server run somebody else's.
export const REPOSITORY = "https://github.com/srvrsoorg/serveravatar-core.git";

// Next makes these up for every build, to sign and encrypt what it hands to a browser. One finished
// interface goes to every server, so it holds the names instead, and every server makes its own values.
export const SECRETS = {
  "@panel-preview-id@": () => randomBytes(16).toString("hex"),
  "@panel-preview-signing-key@": () => randomBytes(32).toString("hex"),
  "@panel-preview-encryption-key@": () => randomBytes(32).toString("hex"),
  "@panel-server-actions-key@": () => randomBytes(32).toString("base64"),
};

const ATTEMPTS = 3;
const RETRY_AFTER_MS = 5000;
// It is 6 MB. A connection that needs longer than this altogether is slower than building it here.
const MINUTES = 10;

/**
 * The addresses are read while the interface runs (lib/api/address.js), and the standalone server looks
 * for these files in its own folder. Links, so a changed address only needs a restart.
 */
export function linkSettings(frontend, standalone) {
  for (const name of [".env", ".env.local", ".env.production", ".env.production.local"]) {
    const link = path.join(standalone, name);
    fs.rmSync(link, { force: true });
    if (fs.existsSync(path.join(frontend, name))) fs.symlinkSync(path.join("..", "..", name), link);
  }
}

export function git(repo, args, options = {}) {
  return spawnSync("git", ["-c", `safe.directory=${repo}`, "-C", repo, ...args], {
    encoding: "utf8",
    maxBuffer: 64 * 1024 * 1024,
    ...options,
    // Never wait for somebody to type a password.
    env: { ...process.env, GIT_TERMINAL_PROMPT: "0", ...options.env },
  });
}

/** What ../interface.json says about the code at `rev`, or `{ reason }` when it can't be used. */
export function lookUp({ repo = path.dirname(FRONTEND), rev = "HEAD", frontend = FRONTEND } = {}) {
  const source = git(repo, ["rev-parse", "--verify", "--quiet", `${rev}:frontend`]).stdout?.trim();
  if (!source) return { reason: `${repo} has no frontend/ at ${rev}` };

  let manifest;
  try {
    manifest = JSON.parse(git(repo, ["show", `${rev}:${MANIFEST}`]).stdout);
  } catch {
    return { reason: `there is no ${MANIFEST} at ${rev}` };
  }

  if (!/^[0-9a-f]{40,64}$/.test(manifest.commit ?? "")) return { reason: `${MANIFEST} names no commit` };
  if (manifest.source !== source) return { reason: "the code in frontend/ is not the one it was made from" };

  // Somebody changed the interface on this server, so that is the one to build.
  const inPlace = path.resolve(repo, "frontend") === path.resolve(frontend);
  if (inPlace && git(repo, ["status", "--porcelain", "--", "frontend"]).stdout?.trim() !== "") {
    return { reason: "frontend/ has changes of its own" };
  }

  return manifest;
}

export const isHere = (repo, commit) => git(repo, ["cat-file", "-e", `${commit}:${ARCHIVE}`]).status === 0;

/** Bring the commit into the repository. git checks what it receives against the commit's name. */
export async function download({ repo, commit, repository = REPOSITORY, minutes = MINUTES, wait = RETRY_AFTER_MS }) {
  if (isHere(repo, commit)) return true;
  const until = Date.now() + minutes * 60_000;

  // A fork doesn't have it, the panel's own repository does.
  const origin = git(repo, ["remote", "get-url", "origin"]).stdout?.trim();
  const remotes = [origin && "origin", origin !== repository && repository].filter(Boolean);

  for (let attempt = 1; attempt <= ATTEMPTS; attempt += 1) {
    let missing = 0;

    for (const remote of remotes) {
      const left = until - Date.now();
      if (left <= 0) return false;

      // Under 1 KB/s for a minute is a connection that has died.
      const slow = ["-c", "http.lowSpeedLimit=1000", "-c", "http.lowSpeedTime=60"];
      const result = git(repo, [...slow, "fetch", "--quiet", "--no-tags", "--", remote, refOf(commit)], { timeout: left });
      if (isHere(repo, commit)) return true;

      const said = `${result.error?.message ?? result.stderr}`.trim();
      if (/couldn't find remote ref/i.test(said)) missing += 1;
      console.log(`interface: ${remote}: ${said.split("\n").pop() || `git exit code ${result.status}`}`);
    }

    if (missing === remotes.length) return false;
    if (attempt < ATTEMPTS) await sleep(wait * attempt);
  }

  return false;
}

const ended = (child, name) =>
  new Promise((resolve, reject) => {
    child.on("error", reject);
    child.on("close", (code) => (code === 0 ? resolve() : reject(Object.assign(new Error(`${name} ended with exit code ${code}`), { code }))));
  });

/** git's exit code when it has not got what it was asked for. */
const NOT_THERE = 128;

async function unpack({ repo, commit, to }) {
  fs.mkdirSync(to);

  // Through a file, not straight into tar: tar may end before the pipe to it is closed, and that is
  // an error for the pipe although everything arrived.
  const file = path.join(to, "interface.tar");
  const args = ["-c", `safe.directory=${repo}`, "-C", repo, "cat-file", "blob", `${commit}:${ARCHIVE}`];
  const read = spawn("git", args, { stdio: ["ignore", "pipe", "inherit"] });
  const [unpacked, asked] = await Promise.allSettled([
    pipeline(read.stdout, createBrotliDecompress(), fs.createWriteStream(file)),
    ended(read, "git"),
  ]);
  // Nothing from git is an unexpected end for the pipe too, and git's word is the one that helps.
  if (asked.reason?.code === NOT_THERE) throw asked.reason;
  if (unpacked.reason ?? asked.reason) throw unpacked.reason ?? asked.reason;

  // -m: the files are as new as this installation. The doctor compares them with the code's.
  await ended(spawn("tar", ["-x", "-m", "--no-same-owner", "-f", file, "-C", to], { stdio: ["ignore", "inherit", "inherit"] }), "tar");
  fs.rmSync(file);
}

function giveOwnSecrets(dir) {
  const values = Object.entries(SECRETS).map(([name, make]) => [name, make()]);
  const { secretsIn } = JSON.parse(fs.readFileSync(path.join(dir, NOTE), "utf8"));

  for (const file of secretsIn) {
    const target = path.join(dir, file);
    let text = fs.readFileSync(target, "utf8");
    for (const [name, value] of values) text = text.replaceAll(name, value);
    if (/@panel-[a-z-]+@/.test(text)) throw new Error(`${file} has a placeholder without a value`);
    fs.writeFileSync(target, text);
  }
}

/** Clean up. It worked or it didn't; a file that can't be removed doesn't change that. */
export function tidy(remove) {
  try {
    remove();
  } catch (error) {
    console.log(`interface: could not clean up (${error.message})`);
  }
}

/** Folders of runs that were killed. A run takes seconds, so nobody uses one that is an hour old. */
function removeLeftovers(workshop) {
  for (const name of fs.readdirSync(workshop).filter((entry) => entry.startsWith("interface-"))) {
    const dir = path.join(workshop, name);
    const since = fs.statSync(dir, { throwIfNoEntry: false })?.mtimeMs;
    if (since && Date.now() - since > 3_600_000) fs.rmSync(dir, { recursive: true, force: true });
  }
}

/** Move `made` to `live`. What was there goes to `aside`, and comes back if the move fails. */
function swap(made, live, aside) {
  for (let attempt = 1; ; attempt += 1) {
    const old = path.join(aside, `old-${attempt}`);
    const replaces = fs.existsSync(live);

    try {
      if (replaces) fs.renameSync(live, old);
      fs.renameSync(made, live);
      return;
    } catch (error) {
      if (fs.existsSync(old) && !fs.existsSync(live)) fs.renameSync(old, live);
      // Another run has moved its own there in between: replace that one.
      if (attempt === 5 || !["ENOTEMPTY", "EEXIST", "ENOENT"].includes(error.code)) throw error;
    }
  }
}

/** Put the finished interface of `commit` into `frontend`/.next, or leave .next as it is. */
export async function place({ repo, commit, frontend }) {
  // The web server reads frontend/.next/static itself, whatever the caller's umask is.
  process.umask(0o022);

  // Made in .cache and moved into place, so a full disk or a crash leaves the old interface as it was.
  // Every release ignores .cache: anything left there never looks like a change of the server's own, which
  // would block its next update.
  const workshop = path.join(frontend, ".cache");
  fs.mkdirSync(workshop, { recursive: true });
  removeLeftovers(workshop);

  // A folder for every run: the installer and an update may be at it at the same time.
  const work = fs.mkdtempSync(path.join(workshop, "interface-"));
  const made = path.join(work, "new");

  try {
    await unpack({ repo, commit, to: made });
    giveOwnSecrets(made);
    linkSettings(frontend, path.join(made, "standalone"));

    for (const needed of ["BUILD_ID", "static", "standalone/server.js", "standalone/node_modules/next"]) {
      if (!fs.existsSync(path.join(made, needed))) throw new Error(`${needed} is missing in it`);
    }

    // On the disk before it takes the old one's place. A server that is cut off within the next half
    // minute otherwise comes back with empty files.
    if (spawnSync("sync", ["-f", made]).status > 0) throw new Error("the disk did not take it");
    swap(made, path.join(frontend, ".next"), work);
  } finally {
    // What can't be cleaned up now is a leftover for the next run.
    tidy(() => fs.rmSync(work, { recursive: true, force: true }));
  }
}

/**
 * Take the downloaded commit out of the repository again. Nothing refers to it, but git only clears such
 * things away after thousands of them, and that would be 6 MB for every release until then.
 */
function forget(repo, commit) {
  // Where interfaces are made (pack-interface.mjs), they stay.
  if (git(repo, ["for-each-ref", "--count=1", "refs/interface/"]).stdout !== "") return;

  // Only what is this one's alone. The README beside the archive is in every one of them.
  const { stdout } = git(repo, ["rev-parse", commit, `${commit}^{tree}`, `${commit}:${ARCHIVE}`]);
  const objects = path.resolve(repo, git(repo, ["rev-parse", "--git-path", "objects"]).stdout.trim());

  for (const [id] of stdout.matchAll(/^[0-9a-f]{40,64}$/gm)) {
    fs.rmSync(path.join(objects, id.slice(0, 2), id.slice(2)), { force: true });
  }
}

/** True when the finished interface is in .next. False, with the reason printed, when it has to be built. */
export async function installFinished({ repo = path.dirname(FRONTEND), rev = "HEAD", frontend = FRONTEND, only, ...limits } = {}) {
  try {
    const { reason, commit } = lookUp({ repo, rev, frontend });
    if (reason) {
      console.log(`interface: no finished one for this code (${reason})`);
      return false;
    }

    for (let attempt = 1; ; attempt += 1) {
      if (!(await download({ repo, commit, ...limits }))) {
        console.log("interface: the finished one could not be downloaded");
        return false;
      }
      if (only === "fetch") {
        console.log("interface: the finished one is downloaded");
        return true;
      }

      try {
        await place({ repo, commit, frontend });
        break;
      } catch (error) {
        // Another run was done with it and has just taken it out of the repository. Every run does that
        // once, so this ends by itself; the limit is for a repository that can't be read.
        if (error.code !== NOT_THERE || attempt === 10) throw error;
      }
    }

    console.log(`interface: the finished one is installed (${commit.slice(0, 12)})`);
    tidy(() => forget(repo, commit));
    return true;
  } catch (error) {
    console.log(`interface: the finished one could not be installed (${error.message})`);
    return false;
  }
}

if (process.argv[1] && fs.realpathSync(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const [command, ...rest] = process.argv.slice(2);
  const options = Object.fromEntries(rest.map((argument) => argument.replace(/^--/, "").split(/=(.*)/s, 2)));

  if (!["install", "fetch"].includes(command)) {
    console.error("usage: node scripts/finished-interface.mjs install|fetch [--repo=DIR] [--rev=REV] [--minutes=N]");
    process.exit(64);
  }

  const minutes = Number(options.minutes) || undefined;
  process.exit((await installFinished({ repo: options.repo, rev: options.rev, only: command, minutes })) ? 0 : 1);
}
