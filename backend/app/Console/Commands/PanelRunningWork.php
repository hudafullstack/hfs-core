<?php

namespace App\Console\Commands;

use App\Services\Operations\OperationFeed;
use Illuminate\Console\Command;

/**
 * Say what the panel is working on, for the script that restarts the database servers and Redis
 * after Ubuntu's updates (UpdateRestarts): `running: application_install, backup`, or `idle`.
 */
class PanelRunningWork extends Command
{
    protected $signature = 'panel:running-work';

    protected $description = 'Say which jobs the panel has running or waiting';

    public function handle(OperationFeed $operations): int
    {
        $kinds = $operations->activeKinds();

        $this->line($kinds === [] ? 'idle' : 'running: '.implode(', ', $kinds));

        return self::SUCCESS;
    }
}
