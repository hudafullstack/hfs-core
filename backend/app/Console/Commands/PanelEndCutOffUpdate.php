<?php

namespace App\Console\Commands;

use App\Enums\PanelUpdateStatus;
use App\Models\PanelUpdate;
use App\Services\Panel\InstalledPanelInfo;
use App\Services\Panel\PanelUpdateRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

/**
 * Ends an update that was cut off, and opens the panel again.
 *
 * A server that goes down in the middle of an update comes back with the panel in maintenance and the
 * update "running", which refuses every later one, and nothing on it ever changes that. Running
 * install.sh again is the way out: it does what the update had not done, then calls this.
 */
class PanelEndCutOffUpdate extends Command
{
    protected $signature = 'panel:end-cut-off-update';

    protected $description = 'End an update that was cut off and take the panel out of maintenance (part of running install.sh again)';

    public function handle(PanelUpdateRunner $runner, InstalledPanelInfo $installed): int
    {
        // As install.sh asks (update_is_running).
        $script = rtrim((string) config('panel_update.state_dir'), '/').'/update-[0-9]+\.sh';

        if (Process::timeout(10)->run(['pgrep', '-f', $script])->successful()) {
            $this->warn('An update is running; nothing changed.');

            return self::FAILURE;
        }

        $unfinished = PanelUpdate::query()
            ->whereIn('status', [PanelUpdateStatus::Pending->value, PanelUpdateStatus::Running->value])
            ->get();

        foreach ($unfinished as $update) {
            // It may have finished with nobody watching.
            if ($runner->reconcile($update)->status->inFlight()) {
                $runner->endCutOff($update, $installed->installed());
                $this->line("Update {$update->id} had been cut off; it is over now.");
            }
        }

        if ($this->laravel->isDownForMaintenance()) {
            return $this->call('up');
        }

        return self::SUCCESS;
    }
}
