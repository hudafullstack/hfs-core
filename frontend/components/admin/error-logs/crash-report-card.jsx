"use client";

import { ToggleRight } from "lucide-react";
import { useTranslations } from "next-intl";
import { HeadIcon } from "@/components/ui/head-icon";
import { CrashReportSwitch, useCrashReportState } from "@/components/admin/error-logs/crash-report-switch";

export function CrashReportCard({ setting, brand }) {
  const t = useTranslations("crashReports");
  const state = useCrashReportState(setting);

  return (
    <section aria-label={t("switch", { brand })} className="flex flex-wrap items-center gap-x-4 gap-y-3 rounded-2xl border bg-card p-4 sm:p-5">
      <HeadIcon icon={ToggleRight} />
      <div className="min-w-56 flex-1">
        <h2 className="text-[15px] font-semibold tracking-tight">{t("switch", { brand })}</h2>
        <p className="mt-0.5 text-sm text-muted-foreground">{state}</p>
      </div>
      <CrashReportSwitch setting={setting} brand={brand} />
    </section>
  );
}
