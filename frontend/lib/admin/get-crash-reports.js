import { cache } from "react";
import { z } from "zod";
import { read } from "@/lib/api/read";
import { crashReportSettingSchema, crashReportsSchema } from "@/lib/schemas/crash-report";

// Null without crash reports, and also when nobody could tell: then nothing is asked or shown.
export const getCrashReportSetting = cache(async function getCrashReportSetting() {
  const { data } = await read("/admin/crash-reports/setting", z.object({ crash_reports: crashReportSettingSchema }));
  const setting = data?.crash_reports;

  return setting?.offered ? setting : null;
});

export async function getCrashReports() {
  const result = await read("/admin/crash-reports", z.object({ crash_reports: crashReportsSchema }));

  return { ...result, crashReports: result.data?.crash_reports ?? null };
}
