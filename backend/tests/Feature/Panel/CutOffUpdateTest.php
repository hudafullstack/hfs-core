<?php

use App\Enums\PanelUpdateStatus;
use App\Models\PanelUpdate;
use App\Services\Panel\InstalledPanelInfo;
use App\Services\Panel\UpdateScript;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/*
 * A server that went down in the middle of an update came back with the panel in maintenance and the
 * update "running" for good, also after install.sh had been run again and had said "all checks passed".
 */

beforeEach(function () {
    // Not the file: it would close the panel for every test that runs beside this one.
    config(['app.maintenance' => ['driver' => 'cache', 'store' => 'array']]);
    $this->app->maintenanceMode()->activate([]);

    $this->dir = sys_get_temp_dir().'/cut-off-'.bin2hex(random_bytes(4));
    File::makeDirectory($this->dir);
    config(['panel_update.state_dir' => $this->dir]);
    Process::fake(['*' => Process::result(exitCode: 3)]);

    $this->on = function (string $version): void {
        $this->mock(InstalledPanelInfo::class)->shouldReceive('installed')
            ->andReturn(['version' => $version, 'commit_hash' => str_repeat('b', 40)]);
    };
    $this->cutOff = function (?array $state, string $status = 'running'): PanelUpdate {
        $update = PanelUpdate::create(['status' => $status, 'from_version' => '8.0.4', 'to_version' => '8.0.5', 'started_at' => now()]);
        if ($state !== null) {
            file_put_contents(app(UpdateScript::class)->statePath($update), json_encode($state));
        }

        return $update;
    };
});

afterEach(fn () => File::deleteDirectory($this->dir));

it('ends the update and opens the panel once the installation is on its version', function (string $version) {
    ($this->on)($version);
    $update = ($this->cutOff)(['step' => 'frontend_build', 'status' => 'running']);

    $this->artisan('panel:end-cut-off-update')->assertSuccessful();

    expect($update->refresh()->status)->toBe(PanelUpdateStatus::Succeeded)
        ->and($update->to_commit)->toBe(str_repeat('b', 40))
        ->and($update->finished_at)->not->toBeNull()
        ->and($this->app->isDownForMaintenance())->toBeFalse();
    $this->assertDatabaseHas('activity_logs', ['action' => 'succeeded', 'subject_id' => $update->id]);
})->with(['8.0.5', 'a later one' => '8.0.10']);

it('says at which step it stopped when the panel is on another version', function () {
    ($this->on)('8.0.4');
    $update = ($this->cutOff)(['step' => 'composer_install', 'status' => 'running']);

    $this->artisan('panel:end-cut-off-update')->assertSuccessful();

    expect($update->refresh()->status)->toBe(PanelUpdateStatus::Failed)
        ->and($update->reason)->toBe('composer_install')
        ->and($update->rolled_back)->toBeFalse()
        ->and($this->app->isDownForMaintenance())->toBeFalse();
});

it('also ends one whose script never ran', function () {
    ($this->on)('8.0.4');
    $update = ($this->cutOff)(null, 'pending');

    $this->artisan('panel:end-cut-off-update')->assertSuccessful();

    expect($update->refresh()->status)->toBe(PanelUpdateStatus::Failed)->and($update->reason)->toBe('launch');
});

it('takes the word of a script that did finish', function () {
    ($this->on)('8.0.4');
    $update = ($this->cutOff)(['step' => 'rollback', 'status' => 'failed', 'reason' => 'health_check', 'rolled_back' => true]);

    $this->artisan('panel:end-cut-off-update')->assertSuccessful();

    expect($update->refresh()->reason)->toBe('health_check')->and($update->rolled_back)->toBeTrue();
});

it('changes nothing while an update is running', function () {
    Process::fake(['*' => Process::result()]);
    $update = ($this->cutOff)(['step' => 'migrate', 'status' => 'running']);

    $this->artisan('panel:end-cut-off-update')->assertFailed();

    Process::assertRan(fn ($process) => $process->command === ['systemctl', 'is-active', '--quiet', 'panel-update-*.service']);
    expect($update->refresh()->status)->toBe(PanelUpdateStatus::Running)
        ->and($this->app->isDownForMaintenance())->toBeTrue();
});

it('has nothing to do on a panel without one', function () {
    $this->app->maintenanceMode()->deactivate();

    $this->artisan('panel:end-cut-off-update')->assertSuccessful();

    expect(PanelUpdate::count())->toBe(0);
});

describe('install.sh', function () {
    /** Runs $call with a fake systemctl and sudo; both write down what they were asked. */
    function cutOffInstaller(string $call, int $running): array
    {
        $script = 'set -Eeuo pipefail
            '.installerFunctions('no_update_running', 'end_cut_off_update').'
            systemctl() { echo "systemctl $*"; return '.$running.'; }; sudo() { echo "sudo $*" >&2; return 1; }
            die() { echo "DIE: $*"; exit 1; }; warn() { echo "warn: $*"; }; run() { echo "run $*"; }
            APP_DIR=/panel APP_USER=panel PANEL_PHP_BIN=php LOG_FILE=/dev/stdout
            '.$call.'
            echo CONTINUED';
        exec('bash -c '.escapeshellarg($script).' 2>&1', $out, $code);

        return ['code' => $code, 'out' => implode("\n", $out)];
    }

    it('does not start beside an update, and says what to do about one that hangs', function () {
        $run = cutOffInstaller('no_update_running', running: 0);

        expect($run['code'])->toBe(1)
            ->and($run['out'])->toContain('DIE: the panel is being updated at this moment.')
            ->and($run['out'])->toContain("sudo systemctl stop 'panel-update-*'")
            ->and(cutOffInstaller('no_update_running', running: 3)['out'])->toContain('CONTINUED')
            // Before anything on the server has changed.
            ->and(installerFn('preflight'))->toContain("\n    no_update_running\n");
    });

    it('ends a cut-off update after everything else is done, and never fails over it', function () {
        $run = cutOffInstaller('end_cut_off_update', running: 3);

        expect($run['code'])->toBe(0, $run['out'])
            ->and($run['out'])->toContain('run rm -rf /panel/frontend/.next.panel-previous')
            ->and($run['out'])->toContain('artisan panel:end-cut-off-update')
            ->and($run['out'])->toContain('warn: an earlier update that was cut off could not be ended')
            ->and($run['out'])->toContain('CONTINUED');

        $finish = installerFn('finish');
        expect(strpos($finish, 'artisan config:cache'))->toBeLessThan(strpos($finish, "\n    end_cut_off_update\n"))
            ->and(strpos($finish, "\n    end_cut_off_update\n"))->toBeLessThan(strpos($finish, 'artisan panel:doctor'));
    });
});
