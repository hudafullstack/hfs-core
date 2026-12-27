import { cache } from "react";
import { z } from "zod";
import { read } from "@/lib/api/read";
import { availableUpdateSchema } from "@/lib/schemas/panel-update";

// Null without a newer version, and also when nobody could tell: the dashboard then says nothing.
export const getAvailableUpdate = cache(async function getAvailableUpdate() {
  const { data } = await read("/admin/panel-update/available", z.object({ panel_update: availableUpdateSchema }));
  const update = data?.panel_update;

  return update?.update_available && update.available_version ? update : null;
});
