<?php

namespace App\Services\Server\Applications;

use App\Models\Application;
use App\Services\Server\Php\RuntimeOwnership;
use App\Services\Server\ServerOps;

/**
 * A private writable directory outside the web root: `{appRoot}/private`.
 *
 * `{appRoot}` itself is root-owned and immutable ({@see SiteRootLock}), so PHP apps cannot create,
 * rename or remove runtime files (backups, imports, local caches) directly beside `public_html`.
 * This directory gives them a safe, non-served place to write while the site root stays locked.
 *
 * When the site runs as its own user (OpenLiteSpeed, isolated PHP-FPM), it is owned `user:user`
 * with mode `0700` so the web server account (`nobody` on OpenLiteSpeed) cannot read or write it.
 * On a shared PHP-FPM pool it uses `user:www-data` with mode `0770` so PHP can still write there.
 */
class ApplicationPrivateDirectory
{
    public function __construct(
        private ServerOps $serverOps,
        private SiteRootLock $rootLock,
        private RuntimeOwnership $ownership,
    ) {}

    /**
     * Create `{appRoot}/private` if it does not exist yet.
     *
     * Idempotent and non-destructive: an existing directory (or symlink) is left untouched so
     * custom permissions or user-managed layouts are never overwritten on `sites:resync`.
     *
     * Returns true only when the directory was created by this call.
     */
    public function ensure(Application $application): bool
    {
        if ($application->serving_profile !== 'php' || $application->systemUser === null) {
            return false;
        }

        $directory = $application->privatePath();
        $context = [
            'feature' => 'application',
            'op' => 'private_dir',
            'application' => $application->id,
            'path' => $directory,
        ];

        $existing = $this->serverOps->run(
            ['stat', '-c', '%F', $directory],
            $context,
            timeout: 15,
            expectedExitCodes: [1],
        );

        if ($existing->ok) {
            return false;
        }

        if ($this->rootLock->ensureDirectory($application, $directory, $context)->failed()) {
            return false;
        }

        $owner = $application->systemUser->username;
        $group = $this->ownership->secretFileGroup($application);
        $mode = $this->ownership->runsAsOwnUser($application) ? '0700' : '0770';

        // `-h` so ownership never follows a symlink swapped into place.
        if ($this->serverOps->run(['chown', '-h', "{$owner}:{$group}", $directory], $context, timeout: 15)->failed()) {
            return false;
        }

        return $this->serverOps->run(['chmod', $mode, $directory], $context, timeout: 15)->ok;
    }
}
