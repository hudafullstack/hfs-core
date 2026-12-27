<?php

namespace App\Console\Commands;

use App\Services\Panel\AvailableRelease;
use Illuminate\Console\Command;

class CheckPanelRelease extends Command
{
    protected $signature = 'panel:check-release';

    protected $description = 'Ask the release host for the newest version of the panel, for the notice on the dashboard';

    public function handle(AvailableRelease $releases): int
    {
        $latest = $releases->latest(fresh: true);

        $this->info($latest['checked']
            ? "Newest version: {$latest['version']}"
            : 'The release host could not be asked. Trying again in an hour.');

        return self::SUCCESS;
    }
}
