<?php

namespace App\Services\CrashReports;

use App\Services\Panel\InstalledPanelInfo;
use App\Services\Server\Capabilities\ServerCapabilities;
use App\Services\Server\HostCpus;
use App\Support\OsRelease;

/**
 * What a crash report says about the server: versions, stack and size. Nothing that names it.
 */
class ThisServer
{
    public function __construct(private InstalledPanelInfo $panel, private ServerCapabilities $capabilities, private HostCpus $cpus) {}

    /**
     * @return array{release: ?string, tags: array<string, string>, contexts: array<string, array<string, mixed>>}
     */
    public function facts(): array
    {
        $release = $this->panel->release();
        $system = OsRelease::label();

        return [
            'release' => $release['version'],
            'tags' => array_filter([
                'stack' => $this->capabilities->recordedStack() ?? 'unknown',
                'ubuntu' => $system === null ? null : str_replace('Ubuntu ', '', $system),
                'php' => PHP_VERSION,
                'commit' => $release['commit_hash'] === null ? null : substr($release['commit_hash'], 0, 7),
            ], fn (?string $value): bool => $value !== null),
            'contexts' => ['server' => ['cpus' => $this->cpus->count(), 'memory_mb' => $this->memory()]],
        ];
    }

    private function memory(): ?int
    {
        $file = rtrim((string) config('server.proc_dir', '/proc'), '/').'/meminfo';

        return is_file($file) && preg_match('/^MemTotal:\s+(\d+) kB$/m', (string) @file_get_contents($file), $m) === 1 ? intdiv((int) $m[1], 1024) : null;
    }
}
