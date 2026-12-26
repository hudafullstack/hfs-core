import { cookies } from "next/headers";
import { serverLocale } from "@/lib/i18n/server-locale";
import { apiUrl, panelUrl } from "@/lib/api/address";
import { readWithRetry } from "@/lib/api/retry";

export async function serverFetch(path, { searchParams } = {}) {
  const cookieStore = await cookies();
  const locale = await serverLocale();

  let qs = "";
  if (searchParams) {
    const params = new URLSearchParams();
    for (const [key, value] of Object.entries(searchParams)) {
      if (value !== undefined && value !== null && value !== "") {
        params.set(key, String(value));
      }
    }
    const str = params.toString();
    if (str) qs = `?${str}`;
  }

  // Retry transient failures during nginx reloads and PHP restarts.
  return readWithRetry((signal) =>
    fetch(`${apiUrl()}/api${path}${qs}`, {
      headers: {
        Accept: "application/json",
        "Accept-Language": locale,
        cookie: cookieStore.toString(),
        Referer: panelUrl(),
        Origin: panelUrl(),
      },
      cache: "no-store",
      signal,
    }),
  );
}
