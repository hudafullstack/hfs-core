"use client";

import { useState } from "react";
import { useTranslations } from "next-intl";
import { ArrowUpCircle, X } from "lucide-react";
import Link from "@/components/ui/app-link";
import { Button } from "@/components/ui/button";
import { HoverHint } from "@/components/ui/hover-hint";
import { hideUpdateNotice } from "@/lib/admin/update-notice";

export function UpdateNotice({ installed, available }) {
  const t = useTranslations("panelUpdate");
  const tHero = useTranslations("admin.hero");
  const [hidden, setHidden] = useState(false);

  if (hidden) return null;

  function hide() {
    hideUpdateNotice(available);
    setHidden(true);
  }

  return (
    <section
      aria-label={t("statusAvailable")}
      className="flex flex-wrap items-center gap-x-4 gap-y-3 rounded-xl bg-card bg-gradient-to-r from-primary/[0.09] to-transparent px-4 py-3 ring-1 ring-primary/25"
    >
      <span className="flex size-9 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-primary/20 to-primary/[0.06] text-[var(--primary-700,var(--primary))] ring-1 ring-primary/20 ring-inset dark:text-primary">
        <ArrowUpCircle className="size-5" aria-hidden />
      </span>
      <div className="min-w-48 flex-1 text-sm">
        <h2 className="font-semibold">{t("notice.title", { version: available })}</h2>
        <p className="mt-0.5 text-muted-foreground">
          {t("notice.installed", { version: installed })} {t("subtitle")}
        </p>
      </div>
      <div className="ms-auto flex shrink-0 items-center gap-2">
        <Button asChild size="sm">
          <Link href="/admin/panel-update" prefetch={false}>
            <ArrowUpCircle /> {tHero("update")}
          </Link>
        </Button>
        <HoverHint content={t("notice.hide")}>
          <Button type="button" variant="ghost" size="icon-sm" onClick={hide} aria-label={t("notice.hide")} className="text-muted-foreground">
            <X aria-hidden />
          </Button>
        </HoverHint>
      </div>
    </section>
  );
}
