"use client";

import { useState } from "react";
import { useFormatter, useTranslations } from "next-intl";
import { toast } from "sonner";
import { Loader2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { PendingSwitch } from "@/components/ui/pending-switch";
import { useRefresh } from "@/hooks/use-refresh";
import { answerCrashReports } from "@/lib/api/crash-reports";
import { apiMessage } from "@/lib/api/error-message";
import { parseApiDate } from "@/lib/format/api-date";

export function useCrashReportState(setting) {
  const t = useTranslations("crashReports");
  const format = useFormatter();
  const date = parseApiDate(setting.decided_at);

  if (setting.enabled === null) return t("state.open");
  if (!setting.enabled) return t("state.off");
  return date
    ? t("state.onSince", { date: format.dateTime(date, { dateStyle: "medium" }), sent: setting.sent })
    : t("state.on");
}

/** A switch once there is an answer, the two answers of the question before that. */
export function CrashReportSwitch({ setting, brand }) {
  const t = useTranslations("crashReports");
  const { refreshAndWait } = useRefresh();
  const [enabled, setEnabled] = useState(setting.enabled);
  const [pending, setPending] = useState(null);

  async function answer(next) {
    setPending(next);
    try {
      await answerCrashReports(next);
      setEnabled(next);
      await refreshAndWait();
      toast.success(t(next ? "turnedOn" : "turnedOff"));
    } catch (error) {
      toast.error(apiMessage(error, t("saveFailed")));
    } finally {
      setPending(null);
    }
  }

  if (enabled === null) {
    return (
      <div className="flex flex-wrap items-center gap-2">
        {[false, true].map((value) => (
          <Button key={String(value)} type="button" size="sm" variant="outline" disabled={pending !== null} onClick={() => answer(value)}>
            {pending === value ? <Loader2 className="animate-spin" aria-hidden /> : null}
            {t(value ? "question.yes" : "question.no")}
          </Button>
        ))}
      </div>
    );
  }

  return <PendingSwitch size="lg" checked={enabled} pending={pending !== null} onCheckedChange={answer} aria-label={t("switch", { brand })} />;
}
