import { getCrashReportSetting } from "@/lib/admin/get-crash-reports";
import { getBranding } from "@/lib/branding/get-branding";
import { CrashReportQuestion } from "@/components/dashboard/crash-report-question";

export async function CrashReportQuestionSection() {
  const setting = await getCrashReportSetting();
  if (!setting || setting.enabled !== null) return null;

  const { name } = await getBranding();
  return <CrashReportQuestion brand={name} />;
}
