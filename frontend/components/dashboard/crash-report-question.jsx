"use client";

import { useState } from "react";
import { useTranslations } from "next-intl";
import { toast } from "sonner";
import { Bug, Loader2 } from "lucide-react";
import Link from "@/components/ui/app-link";
import { Button } from "@/components/ui/button";
import { ICON_TILE, ICON_TILE_TONES } from "@/components/ui/head-icon";
import { cn } from "@/lib/utils";
import { answerCrashReports } from "@/lib/api/crash-reports";
import { apiMessage } from "@/lib/api/error-message";

// Both answers look alike on purpose: a yes only counts when a no is just as easy.
export function CrashReportQuestion({ brand }) {
  const t = useTranslations("crashReports");
  const [pending, setPending] = useState(null);
  const [answered, setAnswered] = useState(false);

  if (answered) return null;

  async function answer(enabled) {
    setPending(enabled);
    try {
      await answerCrashReports(enabled);
      setAnswered(true);
      toast.success(t(enabled ? "turnedOn" : "turnedOff"));
    } catch (error) {
      toast.error(apiMessage(error, t("saveFailed")));
    } finally {
      setPending(null);
    }
  }

  const button = (enabled, label) => (
    <Button type="button" size="sm" variant="outline" disabled={pending !== null} onClick={() => answer(enabled)}>
      {pending === enabled ? <Loader2 className="animate-spin" aria-hidden /> : null}
      {label}
    </Button>
  );

  return (
    <section
      aria-label={t("title")}
      className="flex flex-wrap items-center gap-x-4 gap-y-3 rounded-xl bg-card px-4 py-3 ring-1 ring-border"
    >
      <span className={cn("flex size-9 shrink-0 items-center justify-center self-start", ICON_TILE, ICON_TILE_TONES.info)}>
        <Bug className="size-5" aria-hidden />
      </span>
      <div className="min-w-56 flex-1 text-sm">
        <h2 className="font-semibold">{t("question.title", { brand })}</h2>
        <p className="mt-0.5 max-w-3xl leading-relaxed text-muted-foreground">
          {t("question.text")}{" "}
          <Link
            href="/admin/error-logs/crash-reports"
            prefetch={false}
            className="font-medium text-foreground underline underline-offset-4 hover:no-underline"
          >
            {t("question.more")}
          </Link>
        </p>
      </div>
      <div className="ms-auto flex shrink-0 flex-wrap items-center gap-2">
        {button(false, t("question.no"))}
        {button(true, t("question.yes"))}
      </div>
    </section>
  );
}
