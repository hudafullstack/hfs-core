<?php

namespace App\Services\Server\Applications;

use App\Models\Application;
use App\Models\ApplicationUpdate;

/**
 * Records provisioning and deploy steps on the application **as they happen**, so `steps[]`
 * (the frontend's progress indicator while `provisioning`) shows how far a long install got.
 *
 * A scoped singleton: the provisioner opens it for one application and the installers (whose
 * commands all go through `AbstractSiteInstaller::run()`) record through the same instance.
 * One job per worker process, and `open()` resets it anyway. There is deliberately no
 * `close()`: the container discards the instance at the end of the job.
 *
 * Recording is a no-op until something opens it, so an installer run directly in a test
 * writes nowhere.
 */
class ProvisionProgress
{
    private ?Application $application = null;

    /** @var array<int, string> */
    private array $steps = [];

    private ?ApplicationUpdate $update = null;

    private bool $installedBefore = false;

    /**
     * Begin recording for an application, discarding any previous run. The empty list is
     * persisted at once so a retry does not show the old attempt's progress.
     *
     * Except `install_app` where a retry goes on after it ({@see keepsInstalled()}): once the
     * application is installed, no later attempt undoes that. {@see installed()},
     * {@see Application::setupLeftOpen()}
     */
    public function open(Application $application): void
    {
        $this->application = $application;

        // Installed by an earlier attempt, so the site may hold somebody's data by now, and the steps are
        // about to forget it (always for a site that is not PHP): from here on nothing may set it up from
        // nothing ({@see SetupReset}). Straight to the row, as persist() does.
        if ($application->unfinished_setup !== null && in_array('install_app', (array) $application->steps, true)) {
            Application::whereKey($application->getKey())->update(['unfinished_setup' => null]);
            $application->setAttribute('unfinished_setup', null);
            $application->syncOriginalAttribute('unfinished_setup');
        }

        $this->steps = $this->keepsInstalled($application) && in_array('install_app', (array) $application->steps, true)
            ? ['install_app']
            : [];
        $this->installedBefore = $this->steps !== [];

        $this->persist();
    }

    /**
     * PHP sites, and the Node applications that are a git checkout with a setup of their own. Not n8n
     * and Node-RED: they are one npm package, installed again from an empty `node_modules`, and
     * their `install_app` is recorded before npm has finished.
     */
    private function keepsInstalled(Application $application): bool
    {
        return $application->serving_profile === 'php'
            || in_array($application->site_type, ['nodebb', 'uptimekuma'], true);
    }

    /**
     * Whether the application's own setup has finished, in this attempt or an earlier one. Most
     * applications refuse to be installed twice, so a retry then does only what comes after.
     */
    public function installed(): bool
    {
        return in_array('install_app', $this->steps, true);
    }

    /** Whether an earlier attempt had finished it, so this one only does what comes after. */
    public function installedBefore(): bool
    {
        return $this->installedBefore;
    }

    /** The installer reported success, but a check found nothing installed: a retry installs again. */
    public function notInstalled(): void
    {
        $this->steps = array_values(array_diff($this->steps, ['install_app']));

        $this->persist();
    }

    /**
     * Note a completed step. Consecutive repeats collapse (`downloadAndExtract()` runs three
     * commands under `extract`); only the immediately preceding step is compared.
     */
    public function record(string $step): void
    {
        if ($this->application === null) {
            return;
        }

        if ($this->steps !== [] && end($this->steps) === $step) {
            return;
        }

        // Still there from an earlier attempt ({@see open()}).
        if ($step === 'install_app' && ($this->steps[0] ?? null) === $step) {
            return;
        }

        $this->steps[] = $step;

        $this->persist();
    }

    /**
     * Follow one-click update `$update`: `begin()` keeps its `step` column on the current
     * phase. Separate from `open()` because an update must not reset the application's `steps[]`.
     */
    public function trackUpdate(ApplicationUpdate $update): void
    {
        $this->update = $update;
    }

    /**
     * Note a step that is **starting**, for the update being followed. (`record()` runs after
     * a step succeeds.) A no-op unless `trackUpdate()` was called, so installs and deploys
     * write nothing here.
     */
    public function begin(string $step): void
    {
        if ($this->update === null || $this->update->step === $step) {
            return;
        }

        // Straight to the row, as persist() does, so the job's stale instance cannot overwrite it.
        ApplicationUpdate::whereKey($this->update->getKey())->update(['step' => $step]);

        $this->update->setAttribute('step', $step);
        $this->update->syncOriginalAttribute('step');
    }

    /**
     * @return array<int, string>
     */
    public function steps(): array
    {
        return $this->steps;
    }

    /**
     * Written straight to the row, not through the job's model: its later `save()` of `status`
     * would overwrite the steps with a stale copy.
     */
    private function persist(): void
    {
        if ($this->application === null) {
            return;
        }

        Application::whereKey($this->application->getKey())
            ->update(['steps' => json_encode($this->steps)]);

        // Keep the caller's instance in sync with the database.
        $this->application->setAttribute('steps', $this->steps);
        $this->application->syncOriginalAttribute('steps');
    }
}
