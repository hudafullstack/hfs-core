<?php

namespace App\Console\Commands;

use App\Services\Panel\AvailableRelease;
use App\Services\Panel\InstalledPanelInfo;
use Illuminate\Console\Command;

class CheckPanelRelease extends Command
{
    protected $signature = 'panel:check-release';

    protected $description = 'Ask the release host for the newest version of the panel, for the notice on the dashboard';

    public function handle(AvailableRelease $releases, InstalledPanelInfo $installed): int
    {
        $latest = $releases->latest(fresh: true);

        // Remembers whether the code here contains that release already, which the page never asks.
        $releases->isUpdate($installed->release(), $latest);

        $this->info($latest['checked']
            ? "Newest version: {$latest['version']}"
            : 'The release host could not be asked. Trying again in an hour.');

        return self::SUCCESS;
    }
}
