import { useTranslations } from "next-intl";
import { RotateCw } from "lucide-react";
import { ConfirmDialog } from "@/components/ui/confirm-dialog";

// A retry that starts from nothing deletes what the broken setup left behind; `retry_deletes` says what.
export function RetrySetupDialog({ application, open, onOpenChange, pending = false, onConfirm }) {
  const t = useTranslations("applications.details");
  const deletes = application.retry_deletes ?? [];
  const lines = [
    t("retryAsk.files"),
    deletes.includes("database") ? t("retryAsk.database") : null,
    t("retryAsk.save"),
  ];

  return (
    <ConfirmDialog
      open={open}
      onOpenChange={onOpenChange}
      icon={RotateCw}
      tone="destructive"
      title={t("retryAsk.title")}
      description={lines.filter(Boolean).join("\n")}
      confirmLabel={t("retryAsk.confirm")}
      confirmVariant="destructive"
      pending={pending}
      onConfirm={onConfirm}
    />
  );
}
