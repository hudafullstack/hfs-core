import { apiUrl, panelUrl } from "@/lib/api/address";
import { describeCrash, isCrash, routePattern, xsrfToken } from "@/lib/crash-reports/crash";

const one = (value) => (Array.isArray(value) ? value.join("; ") : (value ?? ""));

/**
 * Tells the backend that a page crashed while it was made here. In the name of whoever asked for the page:
 * without a sign-in there is nobody to do it for, and the backend wouldn't take it.
 */
export async function reportServerCrash(error, request, context) {
  if (!isCrash(error)) return;

  const cookie = one(request?.headers?.cookie);
  const token = xsrfToken(cookie);
  if (!token) return;

  try {
    await fetch(`${apiUrl()}/api/crash-reports/page`, {
      method: "POST",
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        cookie,
        "X-XSRF-TOKEN": token,
        Referer: panelUrl(),
        Origin: panelUrl(),
      },
      body: JSON.stringify(describeCrash(error, routePattern(context?.routePath), "server")),
      cache: "no-store",
      signal: AbortSignal.timeout(5000),
    });
  } catch {
    // The page has failed already; its report is not worth a second error.
  }
}
