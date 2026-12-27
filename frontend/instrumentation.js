// Next calls this for every error while it makes a page.
export async function onRequestError(error, request, context) {
  if (process.env.NEXT_RUNTIME !== "nodejs") return;

  const { reportServerCrash } = await import("@/lib/crash-reports/server-crash");
  await reportServerCrash(error, request, context);
}
