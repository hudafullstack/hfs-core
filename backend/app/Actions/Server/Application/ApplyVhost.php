<?php

namespace App\Actions\Server\Application;

use App\Exceptions\Server\Application\ProvisioningFailedException;
use App\Exceptions\Server\WebServer\WebServerConfigRefusedException;
use App\Exceptions\Server\WebServer\WebServerReloadFailedException;
use App\Models\Application;
use App\Services\Server\Applications\ApplicationProvisioner;
use App\Services\Server\ManagedFile;
use App\Services\Server\ServerOpsResult;
use App\Services\Server\WebConfig\WebConfigHistory;
use App\Services\Server\WebServers\WebServerManager;
use Closure;
use Throwable;

/**
 * Rewrite one application's web-server configuration and put it live: write, test, reload.
 *
 * A failed test restores the previous *contents* rather than removing the file (as provisioning
 * does), so a mistyped domain on a live site cannot become an outage. The contents are read off
 * disk, not re-rendered: the render already holds the new domain, and it would overwrite
 * hand-edited files.
 */
class ApplyVhost
{
    public function __construct(
        private WebServerManager $webServers,
        private ApplicationProvisioner $provisioner,
        private ManagedFile $files,
    ) {}

    /**
     * @throws ProvisioningFailedException
     */
    public function execute(Application $application): void
    {
        $driver = $this->webServers->driver();
        $documentRoot = $this->provisioner->documentRoot($application);

        // Keep whatever is currently serving, so a rejected config can be undone.
        $context = ['feature' => 'application', 'op' => 'read_config', 'application' => $application->id];

        // Every file a change can touch (vhost, HTTPS half, conf-folder rules): a rule file left
        // behind would keep the config test failing for every other site.
        $previous = [];

        foreach (array_keys($driver->configFiles($application->load('domains'), $documentRoot)) as $path) {
            $previous[$path] = $this->files->get($path, $context);
        }

        // Web Configuration: an SSH edit of a custom vhost is kept before it is replaced, and the
        // panel's version is recorded only once it is live (not when a refused one was written).
        $history = app(WebConfigHistory::class);
        $history->beforePanelWrite($application);

        try {
            $written = $history->quietly(fn () => $driver->apply($application->load('domains'), $documentRoot));
        } catch (Throwable $exception) {
            $this->restore($application, $previous);

            throw $exception;
        }

        if ($written->failed()) {
            // Some files may hold the change already. On OpenLiteSpeed a refused config test ends
            // here too: the driver tests while it registers the site in the shared file.
            $this->restore($application, $previous);

            throw new ProvisioningFailedException('write_config', $written->reference);
        }

        $test = $driver->test();

        if ($test->failed()) {
            $this->restore($application, $previous);

            throw new ProvisioningFailedException('test_config', $test->reference);
        }

        $reload = $driver->reload();

        if ($reload->failed()) {
            throw new ProvisioningFailedException('reload', $reload->reference);
        }

        $history->recordPanelWrite($application);
    }

    /**
     * For a change already saved in the database: when its configuration is not accepted, `$undo`
     * takes it back. Kept, the next change that succeeds would put a refused one live.
     *
     * A failed reload is not undone: the tested configuration is on disk and agrees with the database.
     *
     * @throws WebServerConfigRefusedException|WebServerReloadFailedException
     */
    public function executeOrUndo(Application $application, Closure $undo): void
    {
        try {
            $this->execute($application);
        } catch (ProvisioningFailedException $exception) {
            if ($exception->step === 'reload') {
                throw new WebServerReloadFailedException($exception->reference);
            }

            $undo();

            throw new WebServerConfigRefusedException($exception->reference);
        } catch (Throwable $exception) {
            $undo();

            throw $exception;
        }
    }

    /**
     * Put the previous configuration back and reload.
     *
     * Does nothing when the previous contents could not be read: writing an empty file over a live
     * config would take the site down. The rejected config stays on disk, but it is not reloaded.
     */
    /** @param  array<string, ServerOpsResult>  $previous */
    private function restore(Application $application, array $previous): void
    {
        $driver = $this->webServers->driver();
        $context = ['feature' => 'application', 'op' => 'restore_config', 'application' => $application->id];

        foreach ($previous as $path => $read) {
            if ($read->ok) {
                $this->files->put($path, $read->output(), $context);
                $driver->link($path, $context);

                continue;
            }

            // Not there before: remove what the change wrote. Only on "no such file"; any other read
            // failure says nothing about whether the file existed.
            if (! str_contains($read->errorOutput(), 'No such file')) {
                continue;
            }

            if (! $driver->isSiteConfPath($application, $path)) {
                $this->files->delete($driver->enabledPathFor($path), $context);
            }
            $this->files->delete($path, $context);
        }

        if ($driver->test()->ok) {
            $driver->reload();
        }
    }
}
