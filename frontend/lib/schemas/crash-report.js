import { z } from "zod";

const settingShape = {
  // False on a panel without crash reports: then nothing about them is shown.
  offered: z.boolean().catch(false),
  // null: nobody has answered yet.
  enabled: z.boolean().nullish().transform((value) => value ?? null),
  decided_at: z.string().nullish(),
  sent: z.number().catch(0),
};

export const crashReportSettingSchema = z.object(settingShape);

export const CRASH_REPORT_KINDS = ["api", "job", "command", "setup", "update", "page"];

const crashReportSchema = z.object({
  id: z.number(),
  kind: z.enum(CRASH_REPORT_KINDS).catch("api"),
  title: z.string(),
  place: z.string().nullish(),
  times: z.number().catch(1),
  first_at: z.string().nullish(),
  last_at: z.string().nullish(),
  sent_at: z.string().nullish(),
  event: z.record(z.string(), z.unknown()).catch({}),
});

export const crashReportsSchema = z.object({
  ...settingShape,
  panel_id: z.string().nullish(),
  keep_days: z.number().catch(90),
  reports: z.array(crashReportSchema).default([]),
});
