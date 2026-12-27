// The backend and the address bar of the crash report tests, both set by the test.
export const answerCrashReports = (enabled) => globalThis.__crashReports.answer(enabled);
export const read = async (path, _schema, options) => {
  globalThis.__crashReports.reads.push(options?.searchParams ? { path, ...options.searchParams } : path);
  const data = await globalThis.__crashReports.responses[path];
  return { data: data ?? null, failed: !data, status: data ? 200 : (globalThis.__crashReports.status ?? 500) };
};
export const notFound = () => {
  throw new Error("not found");
};
export const redirect = (address) => {
  throw new Error(`redirect ${address}`);
};
export const getBranding = async () => ({ name: "ServerAvatar" });
export const usePathname = () => globalThis.__crashReports.pathname;
export const useParams = () => globalThis.__crashReports.params;
export const useSearchParams = () => new URLSearchParams(globalThis.__crashReports.query ?? "");
export const useRouter = () => {
  const go = (address) => globalThis.__crashReports.visits.push(address);
  return { push: go, replace: go, refresh() {} };
};
// What the last error page brings along by itself.
export const Geist = () => ({ variable: "" });
export const Geist_Mono = () => ({ variable: "" });
