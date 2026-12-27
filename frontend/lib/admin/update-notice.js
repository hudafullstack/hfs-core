const HIDDEN_COOKIE = "update_notice_hidden";
const MAX_AGE = 60 * 60 * 24 * 365;

// A cookie and not local storage: the server leaves a hidden notice out of the page.
export function isUpdateNoticeHidden(cookieStore, version) {
  return Boolean(version) && cookieStore.get(HIDDEN_COOKIE)?.value === version;
}

// Holds one version only, so the next release is announced again.
export function hideUpdateNotice(version) {
  document.cookie = `${HIDDEN_COOKIE}=${encodeURIComponent(version)}; path=/; max-age=${MAX_AGE}; samesite=lax`;
}
