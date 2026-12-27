// The backend and the address bar of the crash report tests, both set by the test.
export const answerCrashReports = (enabled) => globalThis.__crashReports.answer(enabled);
export const read = async (path) => {
  globalThis.__crashReports.reads.push(path);
  const data = await globalThis.__crashReports.responses[path];
  return { data: data ?? null, failed: !data };
};
export const getBranding = async () => ({ name: "ServerAvatar" });
export const usePathname = () => globalThis.__crashReports.pathname;
export const useParams = () => globalThis.__crashReports.params;
