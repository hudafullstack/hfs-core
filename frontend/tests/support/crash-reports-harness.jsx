import { IntlProvider } from "use-intl";
import { TooltipProvider } from "@/components/ui/tooltip";
import messages from "../../messages/en.json";

export { CrashReportQuestion } from "@/components/dashboard/crash-report-question";
export { CrashReportQuestionSection } from "@/components/dashboard/crash-report-question-section";
export { CrashReportCard } from "@/components/admin/error-logs/crash-report-card";
export { CrashReportLine } from "@/components/admin/error-logs/crash-report-line";
export { CrashReportList } from "@/components/admin/error-logs/crash-report-list";
export { useCrashReport } from "@/lib/crash-reports/use-crash-report";

export function Providers({ children }) {
  return (
    <IntlProvider locale="en" messages={messages} timeZone="UTC">
      <TooltipProvider>{children}</TooltipProvider>
    </IntlProvider>
  );
}
