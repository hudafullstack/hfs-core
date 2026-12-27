<?php

use App\Enums\ApplicationStatus;
use App\Exceptions\Server\Application\ProvisioningFailedException;
use App\Jobs\ProvisionApplication;
use App\Models\Application;
use App\Models\Database;
use App\Models\SystemUser;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Server\Applications\ApplicationProvisioner;
use App\Services\Server\Applications\InstallerManager;
use App\Services\Server\Applications\ProvisioningBudget;
use App\Services\Server\Applications\SetupReset;
use App\Services\Server\Applications\SetupWindow;
use App\Services\Server\Settings\SystemUpdatesActivity;
use Database\Seeders\PermissionSeeder;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeout;
use Symfony\Component\Process\Process as Symfony;

/*
 * On a new server Ubuntu's first automatic updates restart the database server. A setup in the middle
 * of creating its tables broke, and "Retry setup" failed for ever on the half-filled database.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->owner = SystemUser::create(['username' => 'shopowner', 'home_path' => '/home/shopowner']);
    Sleep::fake();

    $this->site = fn (array $overrides = []): Application => Application::forceCreate([
        'system_user_id' => $this->owner->id, 'name' => 'Shop', 'slug' => 'shop', 'domain' => 'shop.example.com',
        'site_type' => 'moodle', 'serving_profile' => 'php', 'php_version' => '8.4', 'web_root' => '/',
        'status' => 'failed', 'steps' => ['create_database', 'download', 'extract', 'configure'], 'unfinished_setup' => [], ...$overrides,
    ]);
    $this->database = fn (Application $site, string $name = 'shop'): Database => tap(
        Database::create(['name' => $name, 'engine' => 'mysql', 'application_id' => $site->id]),
        fn (Database $database) => $database->users()->create(['username' => $name, 'password' => 'x', 'connection_preference' => 'localhost', 'host' => 'localhost']),
    );

    // The commands asked for; `$starts` are systemd's answers about the database servers, the last one repeated.
    $this->server = function (array $starts = ['1'], int $dropFails = 0): ArrayObject {
        $ran = new ArrayObject;
        Process::fake(function ($process) use ($ran, &$starts, $dropFails) {
            $line = implode(' ', $process->command);
            $ran[] = $line.' '.$process->input;

            if (str_contains($line, 'ActiveEnterTimestampMonotonic')) {
                return Process::result(output: 'Id=mariadb.service'."\n".'ActiveEnterTimestampMonotonic='.(count($starts) > 1 ? array_shift($starts) : $starts[0]));
            }
            if ($dropFails && str_contains((string) $process->input, 'DROP DATABASE')) {
                return Process::result(exitCode: 1, errorOutput: 'gone away');
            }

            return fakeDatabaseAnswer($process) ?? Process::result();
        });

        return $ran;
    };
    $this->ran = fn (ArrayObject $ran, string $needle): int => count(array_filter($ran->getArrayCopy(), fn (string $line): bool => str_contains($line, $needle)));

    $this->timedOut = fn (): ProcessTimedOutException => new ProcessTimedOutException(
        new SymfonyTimeout(new Symfony(['systemctl']), SymfonyTimeout::TYPE_GENERAL), new ProcessResult(new Symfony(['systemctl'])),
    );

    // `$outcomes`: what each setup in a row does, true for success.
    $this->provisioner = function (array $outcomes): object {
        $calls = (object) ['count' => 0];
        $this->mock(ApplicationProvisioner::class, function ($mock) use (&$outcomes, $calls) {
            $mock->shouldReceive('closeFailedSetup')->zeroOrMoreTimes();
            $mock->shouldReceive('provision')->andReturnUsing(function (Application $site) use (&$outcomes, $calls) {
                $calls->count++;
                Application::whereKey($site->id)->update(['steps' => json_encode(['create_database', 'extract'])]);

                return array_shift($outcomes) ? ['install_app'] : throw new ProvisioningFailedException('install_app', 'ref');
            });
        });

        return $calls;
    };
    $this->updates = function (int $checks): void {
        $this->mock(SystemUpdatesActivity::class)->shouldReceive('mayBeRunning')->andReturnUsing(function () use (&$checks) {
            return $checks-- > 0;
        });
    };
    $this->run = function (Application $site): Application {
        (new ProvisionApplication($site->id))->handle(app(ApplicationProvisioner::class), app(ActivityLogger::class));

        return $site->fresh();
    };
});

describe('starting from nothing', function () {
    it('deletes the database and the files of a setup that never finished', function () {
        $site = ($this->site)();
        $database = ($this->database)($site);
        $site->forceFill(['unfinished_setup' => ['database_id' => $database->id]])->save();
        $ran = ($this->server)();
        app(SetupReset::class)->run($site->fresh());

        expect(Database::query()->count())->toBe(0)
            ->and(($this->ran)($ran, 'DROP DATABASE'))->toBe(1)
            ->and(($this->ran)($ran, 'runuser -u shopowner -- find /home/shopowner/shop/public_html -mindepth 1 -delete'))->toBe(1)
            ->and(($this->ran)($ran, 'runuser -u shopowner -- find /home/shopowner/shop/moodledata -mindepth 1 -delete'))->toBe(1)
            ->and($site->fresh()->unfinished_setup)->toBe([]);
    });

    it('touches nothing of :dataset', function (array $attributes) {
        $site = ($this->site)();
        $database = ($this->database)($site);
        $site->forceFill(['unfinished_setup' => ['database_id' => $database->id], ...$attributes])->save();
        $ran = ($this->server)();
        app(SetupReset::class)->run($site->fresh());

        expect(Database::query()->count())->toBe(1)->and(count($ran))->toBe(0);
    })->with([
        'an active site' => [['status' => 'active']],
        'a site from before this was recorded' => [['unfinished_setup' => null]],
        'a site whose application is installed' => [['steps' => ['install_app', 'configure']]],
        'a site without an installer' => [['site_type' => 'php']],
        'a container site' => [['serving_profile' => 'container']],
    ]);

    it('never forgets that a site has been active', function () {
        $site = ($this->site)(['unfinished_setup' => ['database_id' => 5]]);
        $site->update(['status' => ApplicationStatus::Active]);
        $site->update(['status' => ApplicationStatus::Failed]);

        expect($site->fresh()->unfinished_setup)->toBeNull()
            ->and(app(SetupReset::class)->allowed($site->fresh()))->toBeFalse();
    });

    it('keeps a database somebody attached to the site', function () {
        $site = ($this->site)();
        $own = ($this->database)($site);
        $attached = ($this->database)($site, 'theirs');
        $site->forceFill(['unfinished_setup' => ['database_id' => $own->id]])->save();
        ($this->server)();
        app(SetupReset::class)->run($site->fresh());

        expect(Database::query()->pluck('id')->all())->toBe([$attached->id]);
    });

    it('keeps its database when it now belongs to another site', function () {
        $site = ($this->site)();
        $database = ($this->database)(($this->site)(['name' => 'Other', 'slug' => 'other', 'domain' => 'o.example.com']));
        $site->forceFill(['unfinished_setup' => ['database_id' => $database->id]])->save();
        ($this->server)();
        app(SetupReset::class)->run($site->fresh());

        expect($database->fresh())->not->toBeNull();
    });

    it('stops before the files when the database cannot be deleted', function () {
        $site = ($this->site)();
        $database = ($this->database)($site);
        $site->forceFill(['unfinished_setup' => ['database_id' => $database->id]])->save();
        $ran = ($this->server)(['1'], 1);

        expect(fn () => app(SetupReset::class)->run($site->fresh()))->toThrow(ProvisioningFailedException::class)
            ->and($database->fresh())->not->toBeNull()
            ->and(($this->ran)($ran, '-delete'))->toBe(0);
    });
});

describe('the setup', function () {
    it('waits for the updates and says so meanwhile', function () {
        ($this->server)();
        ($this->updates)(3);
        $calls = ($this->provisioner)([true]);
        $site = ($this->site)(['status' => 'provisioning', 'steps' => []]);
        $notices = [];
        Sleep::whenFakingSleep(function () use ($site, &$notices) {
            $notices[] = $this->actingAs($this->admin)->getJson("/api/applications/{$site->id}")->json('application.setup_notice');
        });

        expect(($this->run)($site)->status)->toBe(ApplicationStatus::Active)
            ->and($calls->count)->toBe(1)
            ->and($notices)->toBe(array_fill(0, 3, __('application.setup_notice.system_updates')))
            ->and(SetupWindow::isWaiting($site->id))->toBeFalse();
    });

    it('goes on when the updates take longer than the limit', function () {
        config(['server.setup_updates_wait' => 20]);
        ($this->server)();
        ($this->updates)(PHP_INT_MAX);
        $calls = ($this->provisioner)([true]);

        expect(($this->run)(($this->site)(['steps' => []]))->status)->toBe(ApplicationStatus::Active)->and($calls->count)->toBe(1);
        Sleep::assertSleptTimes(4);
    });

    it('does not wait for a site that needs no database', function (array $attributes) {
        ($this->server)();
        ($this->updates)(PHP_INT_MAX);
        ($this->provisioner)([true]);
        ($this->run)(($this->site)(['steps' => [], ...$attributes]));

        Sleep::assertNeverSlept();
    })->with([[['site_type' => 'php']], [['site_type' => 'statamic']], [['site_type' => 'static', 'serving_profile' => 'static']]]);

    it('runs once more, from nothing, when the database server was restarted in the middle', function () {
        $ran = ($this->server)(['100', '200']);
        ($this->updates)(0);
        $calls = ($this->provisioner)([false, true]);
        $site = ($this->site)(['steps' => []]);
        $database = ($this->database)($site);
        $site->forceFill(['unfinished_setup' => ['database_id' => $database->id]])->save();

        $site = ($this->run)($site);
        expect($site->status)->toBe(ApplicationStatus::Active)
            ->and($site->unfinished_setup)->toBeNull()
            ->and($calls->count)->toBe(2)
            ->and(($this->ran)($ran, 'DROP DATABASE'))->toBe(1);
    });

    it('fails at once when the database server was not restarted, and twice at most when it was', function (array $starts, int $setups) {
        ($this->server)($starts);
        ($this->updates)(0);
        $calls = ($this->provisioner)([false, false, false]);

        $site = ($this->run)(($this->site)(['steps' => []]));
        expect($site->status)->toBe(ApplicationStatus::Failed)
            ->and($site->failed_step)->toBe('install_app')
            ->and($calls->count)->toBe($setups);
    })->with([[['100'], 1], [['100', '200', '300', '400'], 2]]);

    it('does not repeat the setup of a site from before this was recorded', function () {
        ($this->server)(['100', '200']);
        ($this->updates)(0);
        $calls = ($this->provisioner)([false, true]);
        ($this->run)(($this->site)(['steps' => [], 'unfinished_setup' => null]));

        expect($calls->count)->toBe(1);
    });

    it('starts from nothing on a retry, but not on the first run', function (array $steps, int $dropped) {
        $ran = ($this->server)();
        ($this->updates)(0);
        ($this->provisioner)([true]);
        $site = ($this->site)(['steps' => $steps]);
        $database = ($this->database)($site);
        $site->forceFill(['unfinished_setup' => ['database_id' => $database->id]])->save();
        ($this->run)($site);

        expect(($this->ran)($ran, 'DROP DATABASE'))->toBe($dropped);
    })->with(['retry' => [['create_database', 'download'], 1], 'first run' => [[], 0]]);

    it('remembers the database it created, only while the setup is unfinished', function (?array $unfinished) {
        ($this->server)();
        $site = ($this->site)(['site_type' => 'wordpress', 'steps' => [], 'unfinished_setup' => $unfinished]);
        $manager = app(InstallerManager::class);
        (new ReflectionMethod($manager, 'provisionDatabase'))->invoke($manager, $site, ['mysql']);

        expect($site->fresh()->unfinished_setup)->toBe($unfinished === null ? null : ['database_id' => Database::query()->sole()->id]);
    })->with(['unfinished' => [[]], 'not recorded' => [null]]);

    it('keeps waiting while systemd is too busy to answer, and then sets the site up', function () {
        $asked = 0;
        Process::fake(function ($process) use (&$asked) {
            $line = implode(' ', $process->command);
            if (str_contains($line, 'ActiveState')) {
                return ++$asked < 3 ? throw ($this->timedOut)() : Process::result(output: "inactive\ninactive");
            }

            return str_contains($line, 'ActiveEnterTimestampMonotonic') ? throw ($this->timedOut)() : (fakeDatabaseAnswer($process) ?? Process::result());
        });
        $this->instance(SystemUpdatesActivity::class, new SystemUpdatesActivity('/nonexistent'));
        $calls = ($this->provisioner)([true]);

        expect(($this->run)(($this->site)(['steps' => []]))->status)->toBe(ApplicationStatus::Active)->and($calls->count)->toBe(1);
        Sleep::assertSleptTimes(2);
    });

    it('keeps waiting while the updates restart Redis', function () {
        ($this->server)();
        ($this->updates)(2);
        Cache::shouldReceive('put', 'forget', 'get')->andThrow(new RedisException('Connection refused'));

        app(SetupWindow::class)->wait(($this->site)());

        Sleep::assertSleptTimes(2);
        expect(SetupWindow::isWaiting(1))->toBeFalse();
    });

    it('does not repeat a setup when nobody knows whether the database server was restarted', function (array $answers) {
        Process::fake(function ($process) use (&$answers) {
            if (str_contains(implode(' ', $process->command), 'ActiveEnterTimestampMonotonic')) {
                return array_shift($answers) ? Process::result(output: 'Id=mariadb.service') : throw ($this->timedOut)();
            }

            return fakeDatabaseAnswer($process) ?? Process::result();
        });
        ($this->updates)(0);
        $calls = ($this->provisioner)([false, true]);
        $site = ($this->run)(($this->site)(['steps' => []]));

        expect($site->status)->toBe(ApplicationStatus::Failed)->and($site->failed_step)->toBe('install_app')->and($calls->count)->toBe(1);
    })->with(['before' => [[false, true]], 'after' => [[true, false]]]);

    it('is given the time to wait', function () {
        config(['server.setup_updates_wait' => 0]);
        $budget = app(ProvisioningBudget::class);
        [$moodle, $php] = [$budget->forSiteType('moodle'), $budget->forSiteType('php')];
        config(['server.setup_updates_wait' => 900]);

        expect($budget->forSiteType('moodle'))->toBe($moodle + 900)->and($budget->forSiteType('php'))->toBe($php);
    });
});

it('says through the API what a retry would delete', function (array $attributes, ?array $expected) {
    ($this->server)();
    $site = ($this->site)($attributes);

    $this->actingAs($this->admin)->getJson("/api/applications/{$site->id}")->assertOk()->assertJsonPath('application.retry_deletes', $expected);
})->with([
    'with its database' => [['unfinished_setup' => ['database_id' => 7]], ['files', 'database']],
    'before the database' => [[], ['files']],
    'running' => [['status' => 'provisioning'], null],
    'active' => [['status' => 'active'], null],
    'not recorded' => [['unfinished_setup' => null], null],
    'installed' => [['steps' => ['install_app']], null],
    'never got anywhere' => [['steps' => []], null],
]);

it('marks only new one-click sites as unfinished, through the API', function (string $type, array $fields, ?array $expected) {
    Queue::fake();
    Process::fake(fn ($process) => fakeDatabaseAnswer($process) ?? Process::result());
    $this->actingAs($this->admin)->postJson('/api/applications', [
        'name' => 'new', 'domain' => 'new.example.com', 'system_user_id' => $this->owner->id, 'site_type' => $type, ...$fields,
    ])->assertCreated();

    expect(Application::query()->sole()->unfinished_setup)->toBe($expected);
})->with([
    ['wordpress', ['site_title' => 'Shop', 'admin_user' => 'admin', 'admin_email' => 'admin@example.com', 'admin_password' => 'SomethingLong1!'], []],
    ['static', [], null],
]);
