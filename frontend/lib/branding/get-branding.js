import { cache } from "react";
import { apiUrl } from "@/lib/api/address";
import { brandingSchema } from "@/lib/schemas/branding";
import { DEFAULT_BRANDING, mergeBranding } from "@/lib/branding/merge-branding";

export const getBranding = cache(async () => {
  // While the interface is built there is no API yet.
  if (!apiUrl()) return { ...DEFAULT_BRANDING };

  try {
    const res = await fetch(`${apiUrl()}/api/branding`, {
      next: { revalidate: 3600, tags: ["branding"] },
    });

    if (!res.ok) return { ...DEFAULT_BRANDING };

    const data = await res.json();
    const parsed = brandingSchema.safeParse(data?.branding);

    return mergeBranding(parsed.success ? parsed.data : data?.branding);
  } catch {
    return { ...DEFAULT_BRANDING };
  }
});
