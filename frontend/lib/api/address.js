// Where the panel's API and the panel itself live.
//
// Read while the interface runs, never while it is built: a release brings one finished interface for
// every server (scripts/finished-interface.mjs). The installer writes both addresses to
// .env.production, and the browser finds the API's on <html> (app/layout.jsx).

// Not `process.env.NEXT_PUBLIC_…` in one piece: Next replaces that with its value at build time.
const env = process.env;

let known;

/** The API's address, without /api at the end. */
export function apiUrl() {
  if (typeof document === "undefined") return env.NEXT_PUBLIC_API_URL;

  // Kept, because app/global-error.jsx brings its own <html>.
  known ??= document.documentElement.dataset.apiUrl;
  return known ?? env.NEXT_PUBLIC_API_URL;
}

/** The panel's own address. Only the server knows it. */
export function panelUrl() {
  return env.NEXT_PUBLIC_APP_URL;
}
