import { notFound } from "next/navigation";
import { getTranslations } from "next-intl/server";
import { FileX, ListChecks, Send } from "lucide-react";
import { cn } from "@/lib/utils";
import { getCrashReports } from "@/lib/admin/get-crash-reports";
import { getBranding } from "@/lib/branding/get-branding";
import { redirectOutOfRange } from "@/lib/tables/redirect-out-of-range";
import { PANEL_CARD } from "@/lib/theme/card-chrome";
import { CrashReportList, CrashReportPager } from "@/components/admin/error-logs/crash-report-list";
import { CrashReportCard } from "@/components/admin/error-logs/crash-report-card";
import { LoadFailed } from "@/components/data-table/load-failed";
import { NavTransitionProvider } from "@/components/data-table/nav-transition";
import { BackLink } from "@/components/ui/back-link";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { CopyButton } from "@/components/ui/copy-button";
import { PageHeader } from "@/components/ui/page-header";
import { PointList } from "@/components/ui/point-list";

export const dynamic = "force-dynamic";

export async function generateMetadata() {
  const t = await getTranslations("crashReports");
  return { title: t("title") };
}

function SectionCard({ icon, title, children, className }) {
  return (
    <Card className={cn("gap-0 pb-0", PANEL_CARD)}>
      <CardHeader className="border-b">
        <CardTitle icon={icon} as="h2">{title}</CardTitle>
      </CardHeader>
      <CardContent className={className}>{children}</CardContent>
    </Card>
  );
}

export default async function CrashReportsPage({ searchParams }) {
  const sp = await searchParams;
  const [t, tLog, { name: brand }, { crashReports, meta, failed, status, failure, message }] = await Promise.all([
    getTranslations("crashReports"),
    getTranslations("errorLogs"),
    getBranding(),
    getCrashReports(sp),
  ]);

  // A panel without crash reports doesn't have this page either.
  if (status === 404) notFound();
  redirectOutOfRange("/admin/error-logs/crash-reports", sp, meta, failed);

  return (
    <div className="space-y-6">
      <div className="space-y-3">
        <BackLink href="/admin/error-logs">{tLog("title")}</BackLink>
        <PageHeader title={t("title")} subtitle={t("subtitle", { brand })} />
      </div>

      {failed || !crashReports ? (
        <LoadFailed status={status} failure={failure} message={message} />
      ) : (
        <>
          <CrashReportCard setting={crashReports} brand={brand} />

          <div className="grid gap-6 @3xl/page:grid-cols-2">
            <SectionCard icon={ListChecks} title={t("contains.title")} className="space-y-4 px-5 py-5 text-sm">
              <PointList text={t("contains.points")} />
            </SectionCard>
            <SectionCard icon={FileX} title={t("never.title")} className="space-y-4 px-5 py-5 text-sm">
              <PointList text={t("never.points")} />
            </SectionCard>
          </div>

          <SectionCard icon={Send} title={t("list.title")} className="p-0">
            <NavTransitionProvider>
              <CrashReportList reports={crashReports.reports} />
              <CrashReportPager meta={meta} />
            </NavTransitionProvider>
            <div className="flex flex-wrap items-center gap-x-6 gap-y-2 border-t bg-muted/30 px-5 py-3 text-xs text-muted-foreground">
              <p>{t("list.rules", { days: crashReports.keep_days })}</p>
              {crashReports.panel_id ? (
                <p className="flex min-w-0 items-center gap-1">
                  {t("list.panelId")} <span className="font-mono break-all">{crashReports.panel_id}</span>
                  <CopyButton value={crashReports.panel_id} label={t("list.copyPanelId")} />
                </p>
              ) : null}
            </div>
          </SectionCard>
        </>
      )}
    </div>
  );
}
