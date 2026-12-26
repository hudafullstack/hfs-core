import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import createNextIntlPlugin from 'next-intl/plugin';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const withNextIntl = createNextIntlPlugin('./i18n/request.js');

function buildWorkers() {
  const override = process.env.PANEL_BUILD_CPUS;

  if (override !== undefined && override !== '') {
    const parsed = Number.parseInt(override, 10);

    if (Number.isNaN(parsed) || parsed < 1) {
      return undefined;
    }

    return parsed;
  }

  // Use Next's default when Linux memory statistics aren't available.
  let availableMb;

  try {
    const meminfo = fs.readFileSync('/proc/meminfo', 'utf8');
    const match = meminfo.match(/^MemAvailable:\s+(\d+) kB$/m);

    if (!match) {
      return undefined;
    }

    availableMb = Math.floor(Number(match[1]) / 1024);
  } catch {
    return undefined;
  }

  const cores = Math.max(1, os.cpus()?.length ?? 1);

  // Limit build workers on low-memory machines to avoid running out of memory.
  if (availableMb >= 6144) {
    return undefined;
  }

  if (availableMb >= 3072) {
    return Math.min(2, cores);
  }

  return 1;
}

const workers = buildWorkers();

const nextConfig = {
  output: 'standalone',
  outputFileTracingRoot: __dirname,
  // next/image isn't used, so its image library (19 MB, a different one per processor type) stays out.
  images: { unoptimized: true },
  outputFileTracingExcludes: { '*': ['node_modules/sharp/**', 'node_modules/@img/**'] },
  experimental: {
    ...(workers === undefined ? {} : { cpus: workers }),
    // Half a gigabyte of cache for the next build. A server never uses it, and writing it costs a
    // fifth of the build's memory.
    turbopackFileSystemCacheForBuild: false,
  },
};

export default withNextIntl(nextConfig);
