<?php

namespace App\Console\Commands;

use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\ApplicationRun;
use App\Services\Server\Applications\ApplicationProvisioner;
use App\Services\Server\Applications\ContainerReadinessCheck;
use App\Services\Server\Applications\ContainerSupervisor;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Notes the container sites that answer again.
 *
 * A site that answered too late for its check stayed "not answering" until somebody restarted, changed or
 * redeployed it (a Mautic that needed six minutes on a busy server). Here each such site is asked once,
 * shortly; nothing is waited for or started, and a site that still does not answer keeps its reason.
 *
 * In the scheduler, not in the queue, so sites that are down never hold up the queue worker. The other
 * scheduled commands wait for this one, so it stops looking after BUDGET_SECONDS; the order is a new
 * one each time, so every site gets its turn.
 */
class LookAgainAtContainers extends Command
{
    /** A stopped site is no failure, and one that exited does not come back by itself. */
    private const STATES = ['not_answering', 'restarting'];

    private const BUDGET_SECONDS = 20;

    protected $signature = 'containers:look-again';

    protected $description = 'Ask the container sites that did not answer once more, and note the ones that do';

    /** Asked by the scheduler, so a server without such a site doesn't start PHP for nothing. */
    public static function due(): bool
    {
        return self::sites()->exists();
    }

    /** @return Builder<Application> */
    private static function sites(): Builder
    {
        return Application::query()
            ->where('serving_profile', 'docker')
            ->where('status', ApplicationStatus::Active->value)
            ->whereNull('disabled_at')
            ->whereIn('container_status', self::STATES)
            // A redeploy that is on its way records its own result.
            ->whereNotIn('id', ApplicationRun::query()->inFlight()->select('application_id'));
    }

    public function handle(ContainerSupervisor $containers, ContainerReadinessCheck $check, ApplicationProvisioner $provisioner): int
    {
        $sites = self::sites()->with('systemUser')->inRandomOrder()->get();

        $until = now()->addSeconds(self::BUDGET_SECONDS);
        $back = 0;

        foreach ($sites as $site) {
            if (now()->greaterThanOrEqualTo($until)) {
                break;
            }

            try {
                $back += $check->answersAgain($site, $provisioner->documentRoot($site), $containers) ? 1 : 0;
            } catch (Throwable $e) {
                // One site must not keep the others from being asked.
                report($e);
            }
        }

        $this->info("{$back} container site(s) answer again.");

        return self::SUCCESS;
    }
}
