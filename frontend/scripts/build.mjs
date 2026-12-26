// `npm run build`.
//
// On a server it takes the finished interface of the release (scripts/finished-interface.mjs) and builds
// only when there is none for this code or it can't be downloaded. The updaters up to v8.0.3 run `npm ci` and this command, so
// already the update to the first release with a finished interface builds nothing.
//
// Everywhere else it is a real build, and `npm run build:source` is that build everywhere. The
// installer and the later updaters call both scripts by name.
import { spawnSync } from "node:child_process";
import fs from "node:fs";
import path from "node:path";
import { FRONTEND, installFinished, tidy } from "./finished-interface.mjs";

const PACKAGES = path.join(FRONTEND, "node_modules");

function npm(...args) {
  const { signal, status } = spawnSync("npm", args, { cwd: FRONTEND, stdio: "inherit" });

  // Killed for lack of memory: end the same way, so the updater can say so.
  if (signal) process.kill(process.pid, signal);
  if (status !== 0) process.exit(status ?? 1);
}

/** On a server this runs with the panel's own Node, which install.sh names in the backend's settings. */
function onServer() {
  try {
    const settings = fs.readFileSync(path.join(FRONTEND, "../backend/.env"), "utf8");
    const [, dir] = settings.match(/^PANEL_NODE_BIN_DIR="?([^"\n]+)/m);
    return fs.realpathSync(path.join(dir, "node")) === fs.realpathSync(process.execPath);
  } catch {
    return false;
  }
}

if (onServer() && (await installFinished())) {
  // 750 MB that only a build needs. The updaters and the installer up to v8.0.3 have just put them here.
  tidy(() => fs.rmSync(PACKAGES, { recursive: true, force: true }));
} else {
  if (!fs.existsSync(path.join(PACKAGES, "next"))) npm("ci", "--no-audit", "--no-fund");
  npm("run", "build:source");
}
