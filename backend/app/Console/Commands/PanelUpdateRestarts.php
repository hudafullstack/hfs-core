<?php

namespace App\Console\Commands;

use App\Services\Panel\UpdateRestarts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

/**
 * Apply Ubuntu's library updates to the running services once and gently, as install.sh now sets up,
 * on a server installed before (see UpdateRestarts).
 *
 * Writes the refresh script, its unit, timer and apt hook, then needrestart's exception, and gives the
 * panel's own PHP-FPM master a reload grace. Writes only what differs; the grace applies when the
 * updater restarts the panel straight after. Runs as root. Idempotent; the updaters only warn when it
 * fails.
 */
class PanelUpdateRestarts extends Command
{
    protected $signature = 'panel:update-restarts
        {--dry-run : Report what would be written, without changing anything}';

    protected $description = 'Refresh running services once after Ubuntu updates, without 502s';

    public function handle(): int
    {
        $slug = (string) config('panel_update.slug', 'panel');
        // '' on a server; a temporary directory in tests.
        $root = rtrim((string) config('panel_update.update_restarts_root', ''), '/');

        if (preg_match('/\A[a-z0-9][a-z0-9-]*\z/', $slug) !== 1) {
            $this->warn("PANEL_SLUG '{$slug}' is not a plain name; nothing changed.");

            return self::SUCCESS;
        }

        $files = [
            $root.UpdateRestarts::scriptPath($slug) => [UpdateRestarts::script($slug), 0755],
            $root.UpdateRestarts::unitPath($slug) => [UpdateRestarts::unit($slug), 0644],
            $root.UpdateRestarts::timerPath($slug) => [UpdateRestarts::timer($slug), 0644],
            $root.UpdateRestarts::aptHookPath($slug) => [UpdateRestarts::aptHook($slug), 0644],
        ];

        $master = $root.UpdateRestarts::masterConfPath((string) config('panel_update.php_version', '8.4'), $slug);
        $graced = is_file($master) ? UpdateRestarts::masterWithGrace((string) file_get_contents($master)) : null;

        if ($graced !== null) {
            $files[$master] = [$graced, fileperms($master) & 0777];
        }

        $exception = $root.UpdateRestarts::needrestartConfPath($slug);
        $differs = fn (string $path, string $contents): bool => ! is_file($path) || file_get_contents($path) !== $contents;
        $changed = array_filter($files, fn (array $file, string $path) => $differs($path, $file[0]), ARRAY_FILTER_USE_BOTH);

        // A server without needrestart has nothing restarting services after each package.
        if (is_dir(dirname($exception)) && $differs($exception, UpdateRestarts::needrestartConf($slug))) {
            $changed[$exception] = [UpdateRestarts::needrestartConf($slug), 0644];
        }

        // The timer may be off although its file is right: stopped by hand, or an enable that failed.
        $timer = basename(UpdateRestarts::timerPath($slug));
        $timerOn = $changed === []
            && Process::run(['systemctl', 'is-enabled', '--quiet', $timer])->successful()
            && Process::run(['systemctl', 'is-active', '--quiet', $timer])->successful();

        if ($changed === [] && ! $timerOn) {
            if ($this->option('dry-run')) {
                $this->line("Would enable {$timer}.");

                return self::SUCCESS;
            }

            if (! $this->systemctl('enable', '--now', $timer)) {
                return self::FAILURE;
            }

            $this->info("Enabled {$timer}: a refresh that is still owed is looked for again.");

            return self::SUCCESS;
        }

        if ($changed === []) {
            $this->info('Running services are already refreshed once after Ubuntu updates.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->line('Would write: '.implode(', ', array_keys($changed)).'.');

            return self::SUCCESS;
        }

        // The refresh first, needrestart's exception last: without a working refresh, needrestart has to
        // go on restarting the services itself.
        $refresh = array_diff_key($changed, [$exception => true]);
        $written = array_filter($refresh, fn (array $file, string $path) => $this->write($path, ...$file), ARRAY_FILTER_USE_BOTH);

        if (count($written) !== count($refresh)
            || ! $this->systemctl('daemon-reload')
            || ! $this->systemctl('enable', '--now', $timer)) {
            if (! is_file($root.UpdateRestarts::scriptPath($slug))) {
                @unlink($exception);
            }

            $this->warn('The refresh after Ubuntu updates could not be set up completely; needrestart keeps the settings it had.');

            return self::FAILURE;
        }

        if (isset($changed[$exception]) && ! $this->write($exception, ...$changed[$exception])) {
            return self::FAILURE;
        }

        // An apt run already going read its hooks before ours existed: ask for a refresh now. The script
        // waits until apt is done and does nothing when no service is on an old library.
        if (! @touch($root.UpdateRestarts::pendingPath($slug)) || ! $this->systemctl('start', '--no-block', "{$slug}-apply-updates.service")) {
            $this->warn('The refresh could not be started now; it runs after the next Ubuntu update.');
        }

        $this->info('Updated '.count($changed).' file(s): running services are refreshed once after Ubuntu updates.');

        return self::SUCCESS;
    }

    private function write(string $path, string $contents, int $mode): bool
    {
        // Beside the target and renamed: a half-written apt hook would break every apt run.
        $temporary = $path.'.panel-tmp';

        if (is_dir(dirname($path)) && file_put_contents($temporary, $contents) !== false && chmod($temporary, $mode) && rename($temporary, $path)) {
            return true;
        }

        @unlink($temporary);
        $this->warn("Could not write {$path}.");

        return false;
    }

    private function systemctl(string ...$arguments): bool
    {
        $result = Process::run(['systemctl', ...$arguments]);

        if (! $result->successful()) {
            $this->warn('systemctl '.implode(' ', $arguments).' failed: '.trim($result->errorOutput()));
        }

        return $result->successful();
    }
}
