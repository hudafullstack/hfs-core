<?php

use App\Jobs\ProvisionApplication;
use App\Models\Application;
use App\Models\Database;
use App\Models\SystemUser;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Server\Applications\ApplicationProvisioner;
use App\Services\Server\Settings\SystemUpdatesActivity;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

/*
 * "Retry setup" deletes the files and the database of a setup that never finished. It must never do so once
 * the application was installed, whatever a later attempt forgets. The real job and provisioner; only the
 * commands are fake. The site: a NodeBB whose own installer finished (`install_app`) and that only missed the
 * "does it answer" check, so it is marked failed, but it runs, is served, and is in use.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    Sleep::fake();
    config(['server.applications.readiness.delay' => 0, 'server.applications.readiness.attempts' => 1]);
    $this->mock(SystemUpdatesActivity::class)->shouldReceive('mayBeRunning')->andReturn(false);

    $owner = SystemUser::create(['username' => 'forumowner', 'home_path' => '/home/forumowner']);
    $this->site = Application::forceCreate([
        'system_user_id' => $owner->id, 'name' => 'Forum', 'slug' => 'forum', 'domain' => 'forum.example.com',
        'site_type' => 'nodebb', 'serving_profile' => 'node', 'web_root' => '/', 'app_port' => 4567,
        'status' => 'failed', 'failed_step' => 'verify_serving',
        'steps' => ['ensure_account', 'create_directory', 'create_database', 'download', 'extract', 'configure', 'install_app', 'build', 'start_app'],
        'unfinished_setup' => [],
    ]);
    $this->database = Database::create(['name' => 'forum', 'engine' => 'postgresql', 'application_id' => $this->site->id]);
    $this->database->users()->create(['username' => 'forum', 'password' => 'x', 'connection_preference' => 'localhost', 'host' => 'localhost']);
    $this->site->forceFill(['unfinished_setup' => ['database_id' => $this->database->id]])->save();

    // `$starts`: when the database server last started, per question. A download fails.
    $this->server = function (array $starts): ArrayObject {
        $ran = new ArrayObject;
        Process::fake(function ($process) use ($ran, &$starts) {
            $line = implode(' ', (array) $process->command);
            $ran[] = $line.' '.$process->input;

            return match (true) {
                str_contains($line, 'ActiveEnterTimestampMonotonic') => Process::result(output: 'Id=postgresql@16-main.service ActiveEnterTimestampMonotonic='.(count($starts) > 1 ? array_shift($starts) : $starts[0])),
                str_contains($line, 'git clone') => Process::result(exitCode: 128, errorOutput: 'Could not resolve host: github.com'),
                str_contains($line, 'cat ') && str_contains($line, 'config.json') => Process::result(output: '{"secret": "kept"}'),
                default => fakePostgresOnlyAnswer($process) ?? Process::result(),
            };
        });

        return $ran;
    };
    $this->retry = fn () => (new ProvisionApplication($this->site->id))->handle(app(ApplicationProvisioner::class), app(ActivityLogger::class));
    $this->deletes = fn () => $this->actingAs($this->admin)->getJson("/api/applications/{$this->site->id}")->assertOk()->json('application.retry_deletes');
    $this->emptied = fn (ArrayObject $ran): int => count(array_filter($ran->getArrayCopy(), fn ($line) => str_contains($line, 'find /home/forumowner/forum/public_html -mindepth 1 -delete')));
});

it('says that a retry of an installed site deletes nothing', function () {
    ($this->server)(['1']);

    expect(($this->deletes)())->toBeNull();
});

it('still deletes nothing after one retry that failed', function () {
    $ran = ($this->server)(['1']);
    ($this->retry)();

    expect($this->site->fresh()->failed_step)->toBe('build')
        ->and(($this->emptied)($ran))->toBe(0)
        ->and(Database::query()->count())->toBe(1)
        ->and(($this->deletes)())->toBeNull();
});

it('goes on after the installation on every retry, without downloading or setting up again', function () {
    $ran = ($this->server)(['1']);

    foreach ([1, 2] as $attempt) {
        ($this->retry)();
        $lines = implode("\n", $ran->getArrayCopy());

        expect($lines)->not->toContain('git clone')->not->toContain('nodebb setup')->not->toContain('NODEBB_ADMIN')
            ->and(substr_count($lines, './nodebb build'))->toBe($attempt)
            ->and($this->site->fresh()->steps)->toContain('install_app');
    }
});

it('does not set it up again from nothing, unasked, when the database server restarts during the retry', function () {
    $ran = ($this->server)(['100', '200']);
    expect(($this->deletes)())->toBeNull();
    ($this->retry)();

    expect(['database kept' => Database::query()->whereKey($this->database->id)->exists(), 'folder emptied' => ($this->emptied)($ran)])
        ->toBe(['database kept' => true, 'folder emptied' => 0]);
});

it('keeps the files of an installed PHP site that gets a new database on a retry', function () {
    $this->site->forceFill([
        'site_type' => 'moodle', 'serving_profile' => 'php', 'php_version' => '8.4', 'web_root' => '/public', 'app_port' => null,
        'steps' => ['create_database', 'download', 'extract', 'configure', 'install_app'], 'failed_step' => 'set_password',
        'settings' => ['database_engine' => 'mysql'],
    ])->save();
    $this->database->update(['application_id' => null, 'engine' => 'mysql']);
    expect(($this->deletes)())->toBeNull();

    $ran = new ArrayObject;
    $starts = ['100', '200'];
    Process::fake(function ($process) use ($ran, &$starts) {
        $line = implode(' ', (array) $process->command);
        $ran[] = $line.' '.$process->input;

        return match (true) {
            str_contains($line, 'ActiveEnterTimestampMonotonic') => Process::result(output: 'Id=mysql.service T='.(count($starts) > 1 ? array_shift($starts) : $starts[0])),
            str_contains($line, 'packaging.moodle.org') => Process::result(exitCode: 6, errorOutput: 'Could not resolve host'),
            default => fakeDatabaseAnswer($process) ?? Process::result(),
        };
    });
    ($this->retry)();

    expect(['step' => $this->site->fresh()->failed_step, 'folder emptied' => ($this->emptied)($ran)])->toBe(['step' => 'download', 'folder emptied' => 0]);
});

it('takes a site its owner relabelled for finished', function () {
    $this->site->forceFill([
        'site_type' => 'wordpress', 'serving_profile' => 'php', 'php_version' => '8.4', 'app_port' => null, 'steps' => ['create_database', 'download', 'extract'],
    ])->save();
    ($this->server)(['1']);
    expect(($this->deletes)())->toBe(['files', 'database']);

    foreach (['php', 'wordpress'] as $type) {
        $this->actingAs($this->admin)->putJson("/api/applications/{$this->site->id}/site-type", ['site_type' => $type])->assertOk();
    }

    expect(($this->deletes)())->toBeNull();
});
