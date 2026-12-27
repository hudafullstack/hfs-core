"use client";

import { ArrowRight, Send } from "lucide-react";
import { useTranslations } from "next-intl";
import Link from "@/components/ui/app-link";
import { Button } from "@/components/ui/button";
import { HeadIcon } from "@/components/ui/head-icon";
import { useCrashReportState } from "@/components/admin/error-logs/crash-report-switch";

/** One line on the Error Log: whether errors are reported, and the way to the rest. */
export function CrashReportLine({ setting }) {
  const t = useTranslations("crashReports");
  const state = useCrashReportState(setting);

  return (
    <section aria-label={t("title")} className="flex flex-wrap items-center gap-x-4 gap-y-3 rounded-2xl border bg-card p-4">
      <HeadIcon icon={Send} />
      <div className="min-w-48 flex-1">
        <h2 className="text-sm font-medium">{t("title")}</h2>
        <p className="text-sm text-muted-foreground">{state}</p>
      </div>
      <Button asChild variant="outline" size="sm" className="ms-auto">
        <Link href="/admin/error-logs/crash-reports" prefetch={false}>
          {t("open")}
          <ArrowRight aria-hidden />
        </Link>
      </Button>
    </section>
  );
}
