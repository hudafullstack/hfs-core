<?php

namespace App\Services\Server\WebServers;

use App\Exceptions\Server\WebServer\SiteConfigBusyException;
use App\Models\Application;
use App\Providers\AppServiceProvider;
use App\Services\Server\Certificates\CertificateLock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * One change of a site's web server files at a time: domains, certificates, Web Configuration, bot
 * blocker, 8G firewall, password protection and web root.
 *
 * Each of them reads the files, changes a row, writes, tests, and puts both back when refused. Two at
 * once would undo each other's accepted change, or write over an edit saved in between.
 *
 * Whoever holds it may go through it again (a domain change calls ApplyVhost, which asks for it too),
 * so one instance per request or job ({@see AppServiceProvider}).
 *
 * Taken inside {@see CertificateLock}, never the other way round.
 */
class SiteConfigLock
{
    /** Longer than any holder: a container app may take minutes to come up with a new address. */
    private const TTL = 900;

    /** @var array<int, true> */
    private array $held = [];

    /**
     * @template T
     *
     * @param  callable(): T  $change
     * @param  int  $wait  seconds; a queued job can afford more than a request
     * @return T
     *
     * @throws SiteConfigBusyException nothing was changed
     */
    public function run(Application $application, callable $change, int $wait = 20): mixed
    {
        $id = (int) $application->getKey();

        if (isset($this->held[$id])) {
            return $change();
        }

        $lock = Cache::lock('site-config:'.$id, self::TTL);

        try {
            $lock->block($wait);
        } catch (LockTimeoutException) {
            $reference = (string) Str::uuid();
            Log::channel('server-ops')->warning('another change of this site\'s web server files is running', [
                'feature' => 'application', 'op' => 'site_config_lock_busy', 'application' => $id, 'waited_seconds' => $wait, 'reference' => $reference,
            ]);

            throw new SiteConfigBusyException($reference, busy: true);
        }

        $this->held[$id] = true;

        try {
            // As the change before this one left it: a vhost rendered from what was read before the wait
            // would switch off what that change has switched on. Not over something unsaved.
            if (! $application->isDirty()) {
                $application->refresh();
            }

            return $change();
        } finally {
            unset($this->held[$id]);
            $lock->release();
        }
    }
}
