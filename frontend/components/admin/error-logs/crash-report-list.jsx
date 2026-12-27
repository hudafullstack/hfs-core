"use client";

import { ChevronDown, Clock, Send } from "lucide-react";
import { useFormatter, useTranslations } from "next-intl";
import { Badge } from "@/components/ui/badge";
import { CopyButton } from "@/components/ui/copy-button";
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from "@/components/ui/collapsible";
import { EmptyState } from "@/components/data-table/empty-state";
import { useNavPending } from "@/components/data-table/nav-transition";
import { Pager } from "@/components/data-table/pager";
import { useSetQuery } from "@/hooks/use-set-query";
import { parseApiDate } from "@/lib/format/api-date";

function CrashReportRow({ report }) {
  const t = useTranslations("crashReports");
  const tLog = useTranslations("errorLogs");
  const format = useFormatter();
  const sent = parseApiDate(report.sent_at);
  const text = JSON.stringify(report.event, null, 2);

  return (
    <Collapsible>
      <CollapsibleTrigger className="group flex w-full items-start gap-3 px-5 py-3 text-left transition-colors hover:bg-muted/40 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring">
        <div className="min-w-0 flex-1 space-y-1">
          <p className="flex flex-wrap items-center gap-2 text-sm">
            <span className="min-w-0 font-medium break-words">{report.title}</span>
            {report.times > 1 ? (
              <Badge variant="secondary" className="font-normal tabular-nums">{tLog("occurrences", { count: report.times })}</Badge>
            ) : null}
          </p>
          <p className="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-muted-foreground">
            <span>{t(`kind.${report.kind}`)}</span>
            {report.place ? <span className="font-mono break-all">{report.place}</span> : null}
          </p>
        </div>
        <span className="flex shrink-0 items-center gap-1.5 pt-0.5 text-xs text-muted-foreground tabular-nums">
          {sent ? <Send className="size-3.5" aria-hidden /> : <Clock className="size-3.5" aria-hidden />}
          {sent ? format.dateTime(sent, { dateStyle: "medium", timeStyle: "short" }) : t("list.waiting")}
        </span>
        <ChevronDown className="mt-0.5 size-4 shrink-0 text-muted-foreground transition-transform group-data-[state=open]:rotate-180" aria-hidden />
      </CollapsibleTrigger>
      <CollapsibleContent>
        <div className="space-y-2 border-t bg-muted/20 px-5 py-3">
          <div className="flex items-center justify-between gap-2">
            <p className="text-xs font-medium text-muted-foreground">{t(sent ? "list.exactly" : "list.exactlyWaiting")}</p>
            <CopyButton value={text} label={t("list.copy")} />
          </div>
          <pre className="max-h-[30rem] overflow-auto rounded-md border border-console-border bg-console p-3 font-mono text-xs leading-4 break-words whitespace-pre-wrap text-console-foreground">
            {text}
          </pre>
        </div>
      </CollapsibleContent>
    </Collapsible>
  );
}

export function CrashReportList({ reports }) {
  const t = useTranslations("crashReports");

  if (reports.length === 0) return <EmptyState icon={Send} title={t("list.empty")} description={t("list.emptyHint")} />;

  return (
    <div className="divide-y">
      {reports.map((report) => (
        <CrashReportRow key={report.id} report={report} />
      ))}
    </div>
  );
}

/** The size of a page is the panel's choice here, so there is nothing to choose. */
export function CrashReportPager({ meta }) {
  const setQuery = useSetQuery();
  const pending = useNavPending();
  if (meta.last_page <= 1) return null;

  return (
    <div className="flex justify-center border-t px-4 py-3 sm:justify-end">
      <Pager
        page={meta.current_page}
        lastPage={meta.last_page}
        total={meta.total}
        pending={pending}
        onPageChange={(page) => setQuery({ page: page <= 1 ? undefined : page })}
      />
    </div>
  );
}
