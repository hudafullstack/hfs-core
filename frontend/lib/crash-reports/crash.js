// Errors with a message of their own on the page: too many requests, a panel in maintenance, a request
// the API has already noted. And requests somebody stopped by leaving.
const EXPECTED = new Set(["RateLimitedError", "PanelUnavailableError", "RequestFailedError", "AbortError", "ResponseAborted"]);

// A tab from before an update asks for files that are gone. A reload helps, a report doesn't.
const OLD_TAB = /ChunkLoadError|Loading (?:CSS )?chunk|Failed to load chunk|dynamically imported module|Importing a module script failed|module factory is not available/i;

export function isCrash(error) {
  if (!error || EXPECTED.has(error.name)) return false;
  return !OLD_TAB.test(`${error.name} ${error.message}`);
}

/** `/applications/12/php` with `{ application: "12" }` → `/applications/[application]/php` */
export function pagePattern(pathname, params = {}) {
  const names = new Map();
  for (const [name, value] of Object.entries(params ?? {})) {
    for (const part of [value].flat()) if (part) names.set(String(part), `[${name}]`);
  }
  return String(pathname ?? "")
    .split("/")
    .map((segment) => names.get(segment) ?? names.get(safeDecode(segment)) ?? segment)
    .join("/");
}

/** The file of a route as Next names it → the same pattern: `/(app)/dashboard/page` → `/dashboard` */
export function routePattern(routePath) {
  const segments = String(routePath ?? "")
    .split("/")
    .filter((segment) => segment && !/^\(.*\)$/.test(segment));
  if (["page", "layout", "route", "default", "error", "not-found"].includes(segments.at(-1))) segments.pop();
  return `/${segments.join("/")}`;
}

/** What goes to the panel's own backend. It takes private data out before anything leaves the server. */
export function describeCrash(error, page, side) {
  const text = (value, limit) => (typeof value === "string" ? value.slice(0, limit) : null);
  return {
    name: text(error.name, 100) || "Error",
    message: text(error.message, 2000),
    stack: text(error.stack, 20000),
    page: text(page, 500),
    side,
  };
}

/** Laravel's token, which every write needs, from the cookies of a request or a page. */
export function xsrfToken(cookies) {
  const token = /(?:^|;\s*)XSRF-TOKEN=([^;]+)/.exec(cookies ?? "")?.[1];
  return token ? safeDecode(token) : null;
}

function safeDecode(segment) {
  try {
    return decodeURIComponent(segment);
  } catch {
    return segment;
  }
}
