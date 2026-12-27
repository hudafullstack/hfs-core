import { IntlProvider } from "use-intl";
import { TooltipProvider } from "@/components/ui/tooltip";
import messages from "../../messages/en.json";

export { CrashReportQuestion } from "@/components/dashboard/crash-report-question";
export { CrashReportQuestionSection } from "@/components/dashboard/crash-report-question-section";
export { CrashReportCard } from "@/components/admin/error-logs/crash-report-card";
export { CrashReportLine } from "@/components/admin/error-logs/crash-report-line";
export { CrashReportList, CrashReportPager } from "@/components/admin/error-logs/crash-report-list";
export { getCrashReports } from "@/lib/admin/get-crash-reports";
export { default as CrashReportsPage } from "@/app/admin/error-logs/crash-reports/page";
export { useCrashReport } from "@/lib/crash-reports/use-crash-report";
// The error pages that tell the panel about a crash.
export { default as RootError } from "@/app/error";
export { default as AppError } from "@/app/(app)/error";
export { default as AdminError } from "@/app/admin/error";
export { default as GlobalError } from "@/app/global-error";

export function Providers({ children }) {
  return (
    <IntlProvider locale="en" messages={messages} timeZone="UTC">
      <TooltipProvider>{children}</TooltipProvider>
    </IntlProvider>
  );
}
