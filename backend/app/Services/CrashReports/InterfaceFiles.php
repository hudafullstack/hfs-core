<?php

namespace App\Services\CrashReports;

/**
 * The pages and files the interface on this server consists of. A browser can write anything into a crash
 * report; what is not in here did not come from us.
 */
class InterfaceFiles
{
    /** @var list<list<string>>|null the pages as patterns, in segments */
    private ?array $pages = null;

    /** The page as our own pattern, `/applications/12/php` → `/applications/[application]/php`; null for any other. */
    public function page(string $page): ?string
    {
        $asked = self::segments((string) preg_replace('/[?#].*\z/s', '', $page));

        foreach ($this->pages() as $pattern) {
            if (count($pattern) === count($asked)
                && array_filter($pattern, fn (string $segment, int $i): bool => $segment !== $asked[$i] && ! str_starts_with($segment, '['), ARRAY_FILTER_USE_BOTH) === []) {
                return '/'.implode('/', $pattern);
            }
        }

        return null;
    }

    /** Whether `_next/static/…` or `.next/server/…` is a file of the interface. */
    public function has(string $file): bool
    {
        $file = preg_replace('#\A(?:_next|\.next)/#', '', $file) ?? '';

        return ! str_contains($file, '..')
            && (is_file($this->folder().'/standalone/.next/'.$file) || is_file($this->folder().'/'.$file));
    }

    private function folder(): string
    {
        return rtrim((string) config('crash_reports.interface', dirname(base_path()).'/frontend'), '/').'/.next';
    }

    /** @return list<list<string>> */
    private function pages(): array
    {
        if ($this->pages === null) {
            $list = 'app-path-routes-manifest.json';
            $file = is_file($this->folder().'/standalone/.next/'.$list) ? $this->folder().'/standalone/.next/'.$list : $this->folder().'/'.$list;
            $known = json_decode((string) @file_get_contents($file), true);
            $this->pages = array_values(array_map(self::segments(...), is_array($known) ? $known : []));
        }

        return $this->pages;
    }

    /** @return list<string> */
    private static function segments(string $page): array
    {
        return array_values(array_filter(explode('/', $page), fn (string $segment): bool => $segment !== ''));
    }
}
