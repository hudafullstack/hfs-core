import { useEffect } from "react";
import { useParams, usePathname } from "next/navigation";
import { apiUrl } from "@/lib/api/address";
import { describeCrash, isCrash, pagePattern, xsrfToken } from "@/lib/crash-reports/crash";

// Asked while the page still has the API's address: app/global-error.jsx brings an <html> without it.
if (typeof document !== "undefined") apiUrl();

// A page that crashes again and again, perhaps in its own error page, must not call each time.
const MOST = 3;
let told = 0;

// Not through the usual client: that one sends a visitor whose session has ended to the sign-in, away
// from the page that has just failed. Nobody waits for this, and nobody hears when it doesn't work.
function send(crash) {
  const token = xsrfToken(document.cookie);
  const address = apiUrl();
  if (!token || !address || told >= MOST) return;
  told += 1;

  fetch(`${address}/api/crash-reports/page`, {
    method: "POST",
    credentials: "include",
    // Still goes out when the visitor reloads at once.
    keepalive: true,
    headers: { Accept: "application/json", "Content-Type": "application/json", "X-XSRF-TOKEN": token },
    body: JSON.stringify(crash),
  }).catch(() => {});
}

/** For an error boundary. An error with a digest comes from the server part, which has told already. */
export function useCrashReport(error) {
  const pathname = usePathname();
  const params = useParams();

  useEffect(() => {
    if (error?.digest || !isCrash(error)) return;
    send(describeCrash(error, pagePattern(pathname, params), "browser"));
    // Once per error, not again when the address changes under it.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [error]);
}
