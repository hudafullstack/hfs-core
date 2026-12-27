<?php

namespace App\Services\Server\Applications;

use App\Models\Application;
use App\Services\Server\Settings\SystemUpdatesActivity;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

/**
 * Keeps a one-click setup and Ubuntu's own updates apart.
 *
 * On a new server Ubuntu installs its updates in the first minutes, and a library update restarts the
 * database server. An installer that is creating its tables then loses its connection and stops halfway.
 * So a setup that needs a database waits for the updates, up to a limit. They can also start in the
 * middle of a setup: {@see databaseStarts()} tells whether the database server was restarted meanwhile.
 *
 * The panel has one queue worker, so everything queued behind this setup waits too, certificates
 * included, as it does behind a package install that waits for apt.
 */
class SetupWindow
{
    private const EVERY_SECONDS = 5;

    /** The database servers' units; a PostgreSQL server runs as `postgresql@16-main`. */
    private const UNITS = ['mysql.service', 'mariadb.service', 'mongod.service', 'postgresql@*.service'];

    public function __construct(private SystemUpdatesActivity $updates) {}

    public static function limit(): int
    {
        return max(0, (int) config('server.setup_updates_wait', 900));
    }

    /** Returns when the updates are over or the limit is reached; the setup goes on either way. */
    public function wait(Application $application): void
    {
        $key = self::key($application->id);

        try {
            for ($waited = 0; $waited < self::limit() && $this->updates->mayBeRunning(); $waited += self::EVERY_SECONDS) {
                // Only for the sentence on the page: the updates restart Redis too, and that must not end the setup.
                rescue(fn () => Cache::put($key, true, 60), report: false);
                Sleep::for(self::EVERY_SECONDS)->seconds();
            }
        } finally {
            rescue(fn () => Cache::forget($key), report: false);
        }
    }

    public static function isWaiting(int $applicationId): bool
    {
        return (bool) rescue(fn () => Cache::get(self::key($applicationId)), false, report: false);
    }

    /** When each database server last started. Null when systemd did not say. */
    public function databaseStarts(): ?string
    {
        try {
            $result = Process::timeout(10)->run(['systemctl', 'show', ...self::UNITS, '--property=Id,ActiveEnterTimestampMonotonic']);
        } catch (ProcessTimedOutException) {
            return null;
        }

        $output = trim($result->output());

        return $result->successful() && $output !== '' ? $output : null;
    }

    private static function key(int $applicationId): string
    {
        return 'application-setup-waits:'.$applicationId;
    }
}
