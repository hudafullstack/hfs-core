<?php

namespace App\Jobs;

use App\Enums\ApplicationStatus;
use App\Exceptions\Server\Application\ProvisioningFailedException;
use App\Models\Application;
use App\Services\Server\Applications\ApplicationProvisioner;
use App\Services\Server\Applications\ContainerReadinessCheck;
use App\Services\Server\Applications\ContainerSupervisor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Look once more at a container site whose check had to end early, and record what is true by then.
 *
 * After a refused change the old file is put back inside the same request, with little time left for its
 * start ({@see ContainerSupervisor::putBack()}). The site keeps the state it had until this has looked.
 * Nothing is restarted.
 */
class CheckContainer implements ShouldQueue
{
    use Queueable;

    /** Long enough for a slow start, short enough that the panel is not wrong for long. */
    public const DELAY_SECONDS = 120;

    public int $tries = 1;

    /** Two looks at most. */
    public int $timeout = 2 * ContainerReadinessCheck::MAX_TIMEOUT + 60;

    /** @param  ?string  $kept  the state the site was left with */
    public function __construct(public int $applicationId, public ?string $kept) {}

    public function handle(ContainerSupervisor $containers, ApplicationProvisioner $provisioner): void
    {
        $application = Application::with('systemUser')
            ->where('serving_profile', 'docker')
            ->where('status', ApplicationStatus::Active->value)
            ->whereNull('disabled_at')
            ->find($this->applicationId);

        // Gone or paused, or started, stopped, changed or deployed since: that has the last word.
        if ($application === null || $application->container_status !== $this->kept) {
            return;
        }

        $documentRoot = $provisioner->documentRoot($application);

        // A stop leaves the same null behind; a container somebody stopped is no failure.
        if ($this->kept === null && ! $containers->running($application, $documentRoot)) {
            return;
        }

        try {
            $containers->check($application, $documentRoot);
        } catch (ProvisioningFailedException) {
            // Recorded on the site, with the reason and the container's log. If its owner changed the file
            // while this looked, the old port was asked: once more, for the site as it is now.
            $now = $application->fresh(['systemUser']);

            if ($now !== null && $now->only(['compose', 'app_port']) !== $application->only(['compose', 'app_port'])) {
                rescue(fn () => $containers->check($now, $documentRoot), report: false);
            }
        }
    }
}
