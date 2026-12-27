import { api } from "@/lib/api/client";

export function answerCrashReports(enabled) {
  return api.put("/admin/crash-reports/setting", { enabled });
}
