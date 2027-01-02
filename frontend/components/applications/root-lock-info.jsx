"use client";

import { useState } from "react";
import { useTranslations } from "next-intl";
import {
  Ban,
  ChevronRight,
  CircleCheck,
  FileKey,
  FolderLock,
  ShieldCheck,
} from "lucide-react";
import Link from "@/components/ui/app-link";
import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";

export function RootLockInfo({ label, state, path, envHref = null }) {
  const t = useTranslations("applications.rootLock");
  const [open, setOpen] = useState(false);

  return (
    <>
      <button
        type="button"
        onClick={() => setOpen(true)}
        className="flex w-full items-center gap-3 px-(--card-spacing) py-2.5 text-left transition-colors hover:bg-muted/50"
      >
        <ShieldCheck className="size-4 shrink-0 text-success" aria-hidden />
        <span className="min-w-0 flex-1 text-sm font-medium break-words">
          {label}
        </span>
        <span className="shrink-0 text-sm text-foreground">{state}</span>
        <ChevronRight
          className="size-4 shrink-0 text-muted-foreground"
          aria-hidden
        />
      </button>

      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>{t("infoTitle")}</DialogTitle>
            <DialogDescription>{t("infoIntro")}</DialogDescription>
          </DialogHeader>

          {path ? (
            <div className="flex items-start gap-2.5 rounded-lg border bg-muted/40 px-3 py-2.5">
              <FolderLock
                className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                aria-hidden
              />
              <div className="min-w-0">
                <p className="text-xs text-muted-foreground">
                  {t("folderLabel")}
                </p>
                <p className="font-mono text-sm break-all">{path}</p>
              </div>
            </div>
          ) : null}

          <ul className="space-y-2.5 text-sm">
            <li className="flex items-start gap-2.5">
              <ShieldCheck
                className="mt-0.5 size-4 shrink-0 text-success"
                aria-hidden
              />
              <span>{t("effectOwner")}</span>
            </li>
            <li className="flex items-start gap-2.5">
              <Ban
                className="mt-0.5 size-4 shrink-0 text-warning"
                aria-hidden
              />
              <span>{t("effectNoChanges")}</span>
            </li>
            <li className="flex items-start gap-2.5">
              <CircleCheck
                className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                aria-hidden
              />
              <span>{t("effectPublic")}</span>
            </li>
            <li className="flex items-start gap-2.5">
              <FileKey
                className="mt-0.5 size-4 shrink-0 text-primary"
                aria-hidden
              />
              <span>{t(envHref ? "infoEnv" : "infoEnvUnavailable")}</span>
            </li>
          </ul>

          <DialogFooter showCloseButton>
            {envHref ? (
              <Button asChild>
                <Link href={envHref} prefetch={false} onClick={() => setOpen(false)}>
                  <FileKey className="size-4" aria-hidden />
                  {t("openEnvironment")}
                </Link>
              </Button>
            ) : null}
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}
