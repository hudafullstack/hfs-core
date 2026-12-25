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
    Process::fake(['*' => Process::result(exitCode: 1)]);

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

    Process::assertRan(fn ($process) => $process->command === ['pgrep', '-f', $this->dir.'/update-[0-9]+\.sh']);
    expect($update->refresh()->status)->toBe(PanelUpdateStatus::Running)
        ->and($this->app->isDownForMaintenance())->toBeTrue();
});

it('has nothing to do on a panel without one', function () {
    $this->app->maintenanceMode()->deactivate();

    $this->artisan('panel:end-cut-off-update')->assertSuccessful();

    expect(PanelUpdate::count())->toBe(0);
});

describe('install.sh', function () {
    /** Runs $call with a fake pgrep and sudo. $running is what pgrep answers: 0 yes, 1 no. */
    function cutOffInstaller(string $call, int $running): array
    {
        $script = 'set -Eeuo pipefail
            '.installerFunctions('update_is_running', 'no_update_running', 'update_was_cut_off', 'end_cut_off_update').'
            pgrep() { ASKED="$*"; return '.$running.'; }; sudo() { echo "sudo $*" >&2; return 1; }
            die() { echo "asked for $ASKED"; echo "DIE: $*"; exit 1; }; warn() { echo "warn: $*"; }; run() { echo "run $*"; }
            APP_DIR=/panel APP_USER=panel PANEL_PHP_BIN=php LOG_FILE=/dev/stdout UPDATE_STATE_DIR=/nowhere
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
            ->and($run['out'])->toContain('asked for -f /nowhere/update-[0-9]+\.sh')
            ->and(cutOffInstaller('no_update_running', running: 1)['out'])->toContain('CONTINUED')
            // One that runs was not cut off, whatever its files say.
            ->and(cutOffInstaller('APP_DIR=/ update_was_cut_off', running: 0)['out'])->not->toContain('CONTINUED')
            // Before anything on the server has changed.
            ->and(installerFn('main'))->toContain("\n    preflight\n    no_update_running\n");
    });

    /**
     * A panel whose server went down while an update was writing: the new release's objects and files
     * empty, half its packages there. Then what $call does about it.
     */
    function cutOffCheckout(string $call): array
    {
        $dir = sys_get_temp_dir().'/cut-off-checkout-'.bin2hex(random_bytes(4));
        $script = 'set -Eeuo pipefail; cd "$DIR"
            export GIT_CONFIG_GLOBAL="$DIR/gitconfig" GIT_AUTHOR_NAME=T GIT_AUTHOR_EMAIL=t@example.test GIT_COMMITTER_NAME=T GIT_COMMITTER_EMAIL=t@example.test
            '.installerFunctions('update_is_running', 'update_was_cut_off', 'replace_code', 'end_cut_off_update').'
            run() { "$@" >>"$DIR/log" 2>&1 || { echo "FAILED: $*"; cat "$DIR/log"; exit 1; }; }; warn() { echo "warn: $*"; }; sudo() { :; }
            APP_DIR=$DIR/panel APP_USER=panel PANEL_PHP_BIN=php LOG_FILE=$DIR/log UPDATE_STATE_DIR=$DIR/state REPO_BRANCH=stable REPO_URL=none
            git init -q -b stable official; cd official; mkdir -p backend/{bootstrap/cache,storage/framework/views} frontend
            for ignored in bootstrap/cache storage/framework/views; do printf "*\\n!.gitignore\\n" >backend/$ignored/.gitignore; done
            printf "vendor/\\n.env\\n/database/*.sqlite\\n/storage/framework/down\\n" >backend/.gitignore
            echo one >backend/code.php; echo old >backend/gone.php; git add -A; git commit -qm one
            cd ..; git clone -q --depth 1 "file://$DIR/official" panel
            cd official; echo two >backend/code.php; git rm -q backend/gone.php; echo new >backend/new.php; git add -A; git commit -qm two; git tag v2
            cd ../panel; mkdir -p backend/{vendor/half,database} ../state
            echo secret >backend/.env; echo data >backend/database/panel.sqlite
            touch backend/storage/framework/down; echo \'{"step":"composer_install","status":"running","at":"x"}\' >../state/update-3.json
            git fetch -q --depth 1 origin refs/tags/v2:refs/tags/v2; git checkout -q --force v2
            chmod -R u+w .git/objects; find .git/objects -type f -newer backend/.env -exec truncate -s 0 {} +; truncate -s 0 backend/code.php backend/vendor/half/autoload.php backend/bootstrap/cache/config.php
            echo old >backend/gone.php; touch .git/index.lock
            '.$call;
        mkdir($dir);
        exec('DIR='.escapeshellarg($dir).' bash -c '.escapeshellarg($script).' 2>&1', $out, $code);
        $files = [];
        foreach (['.env', 'database/panel.sqlite', 'code.php', 'new.php', 'gone.php', 'vendor', 'bootstrap/cache/config.php'] as $file) {
            $path = $dir.'/panel/backend/'.$file;
            $files[$file] = is_file($path) ? trim(file_get_contents($path)) : (is_dir($path) ? 'folder' : null);
        }
        File::deleteDirectory($dir);

        return ['code' => $code, 'out' => implode("\n", $out), 'files' => $files];
    }

    it('cannot go on with what such an update left', function () {
        // What the test below repairs is really broken.
        $run = cutOffCheckout('rm .git/index.lock; echo READY; git fetch -q --depth 1 origin stable; echo FETCHED');

        expect($run['out'])->toContain('READY', 'is empty')->not->toContain('FETCHED');
    });

    it('takes the code and its packages from the download alone, and keeps settings and data', function () {
        $run = cutOffCheckout('update_was_cut_off; replace_code
            git status --porcelain; git fsck --no-dangling; git log -1 --format="at %s on %D"; ls "$DIR"; end_cut_off_update; cat ../state/update-3.json
            rm backend/storage/framework/down; ! update_was_cut_off && echo OVER');

        expect($run['code'])->toBe(0, $run['out'])
            ->and($run['files'])->toBe([
                '.env' => 'secret', 'database/panel.sqlite' => 'data',
                'code.php' => 'two', 'new.php' => 'new', 'gone.php' => null,
                'vendor' => null, 'bootstrap/cache/config.php' => null,
            ])
            // No changes of its own, or the next update would be refused.
            ->and($run['out'])->toStartWith('at two on ')
            ->and($run['out'])->not->toContain('panel.download')
            ->and($run['out'])->toContain('"status":"cut_off"', 'OVER');
    });

    it('goes on as always when no update was cut off', function () {
        $run = cutOffInstaller('APP_DIR=/nowhere UPDATE_STATE_DIR=/nowhere; ! update_was_cut_off', running: 1);

        expect($run['out'])->toContain('CONTINUED')
            ->and(installerFn('fetch_source_body'))->toContain('if [[ -d "${APP_DIR}/.git" ]] && update_was_cut_off; then');
    });

    it('leaves an update alone that was started in the panel meanwhile', function () {
        $run = cutOffInstaller('end_cut_off_update', running: 0);

        expect($run['code'])->toBe(0, $run['out'])
            ->and($run['out'])->toContain('warn: an update of the panel was started meanwhile', 'CONTINUED')
            // What it goes back to when it fails.
            ->and($run['out'])->not->toContain('.next.panel-previous', 'artisan');
    });

    it('ends a cut-off update after everything else is done, and never fails over it', function () {
        $run = cutOffInstaller('end_cut_off_update', running: 1);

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
