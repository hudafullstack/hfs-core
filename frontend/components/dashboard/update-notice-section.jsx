import { cookies } from "next/headers";
import { getAvailableUpdate } from "@/lib/admin/get-available-update";
import { isUpdateNoticeHidden } from "@/lib/admin/update-notice";
import { UpdateNotice } from "@/components/dashboard/update-notice";

export async function UpdateNoticeSection() {
  const [update, cookieStore] = await Promise.all([getAvailableUpdate(), cookies()]);
  if (!update || isUpdateNoticeHidden(cookieStore, update.available_version)) return null;

  return <UpdateNotice installed={update.installed_version} available={update.available_version} />;
}
