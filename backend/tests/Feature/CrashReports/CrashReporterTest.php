<?php

use App\Exceptions\Server\Application\ProvisioningFailedException;
use App\Exceptions\Server\Setting\SettingOperationException;
use App\Models\Application;
use App\Models\CrashReport;
use App\Models\PanelUpdate;
use App\Models\User;
use App\Services\CrashReports\CrashReporter;
use App\Services\CrashReports\CrashReports;
use App\Services\Panel\AvailableRelease;
use App\Services\Panel\PanelUpdateRunner;
use App\Services\Panel\UpdateScript;
use App\Services\Runtime\InstallTracker;
use App\Services\Server\ServerOps;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/*
 * Which errors are noted, once each, and what is in a report. Nothing is noted before a yes.
 */

class CrashingJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public bool $handled = false) {}

    public function handle(): void
    {
        $error = new RuntimeException(crashTestText('job'));

        if (! $this->handled) {
            throw $error;
        }

        report($error);
    }
}

beforeEach(function () {
    config(['crash_reports.dsn' => 'https://abc123@reports.example.com/7', 'app.url' => 'https://panel.acme.example']);
    app(CrashReports::class)->decide(true);

    Route::middleware('api')->prefix('api')->group(function () {
        Route::get('/crash-test/{application}/broken', fn (string $application) => throw new RuntimeException(crashTestText('site')));
        Route::get('/crash-test/statement', fn () => DB::table('nothing_like_it')->where('username', 'bob-the-customer')->where('word', 'hunter2')->get());
        Route::get('/crash-test/quoted', fn () => ['a' => 1]['nothing_there']);
        Route::get('/crash-test/busy', fn () => throw new SettingOperationException('ref-1', busy: true));
        Route::get('/crash-test/missing', fn () => abort(404));
        Route::get('/crash-test/command', function () {
            $result = app(ServerOps::class)->run(['useradd', '-m', 'karlheinz'], ['feature' => 'system_user', 'op' => 'create']);

            throw new SettingOperationException($result->reference);
        });
        Route::get('/crash-test/site-command', function () {
            $result = app(ServerOps::class)->run(['runuser', '-u', 'karlheinz', '--', 'php', 'artisan', 'migrate'], ['feature' => 'application', 'op' => 'deploy']);

            throw new SettingOperationException($result->reference);
        });
    });
});

/** Kept away from the place of the error: a word that stands there counts as ours. */
function crashTestText(string $of): string
{
    return match ($of) {
        'job' => 'the job of shop.acme.example broke',
        'site' => 'Site at /home/bob/blue-shop of jane@acme.example broke, see https://shop.acme.example/checkout?id=7',
    };
}

function onlyCrashReport(): CrashReport
{
    expect(CrashReport::count())->toBe(1);

    return CrashReport::firstOrFail();
}

describe('an error of the API', function () {
    it('is noted with its place, and without the names in the address and the message', function () {
        $this->getJson('/api/crash-test/blue-shop/broken?token=geheim')->assertStatus(500);

        $report = onlyCrashReport();
        $error = $report->event['exception']['values'][0];

        expect($report->kind)->toBe('api')
            ->and($report->place)->toBe('GET api/crash-test/{application}/broken')
            ->and($report->times)->toBe(1)
            ->and($report->sent_at)->toBeNull()
            ->and($error['type'])->toBe('RuntimeException')
            ->and($error['value'])->toBe('Site at /home/<name> of <email> broke, see https://<domain>')
            ->and($report->event['user'])->toBe(['id' => app(CrashReports::class)->panelId()])
            ->and($report->event['transaction'])->toBe($report->place)
            ->and($report->event['tags'])->toHaveKeys(['kind', 'php', 'ubuntu', 'stack'])
            ->and($report->event['contexts']['server']['cpus'])->toBeInt()
            ->and(json_encode($report->event))->not->toContain('geheim');
    });

    it('is not noted without a yes', function (?bool $answer) {
        DB::table('settings')->update(['crash_reports' => $answer]);

        $this->getJson('/api/crash-test/blue-shop/broken')->assertStatus(500);

        expect(CrashReport::count())->toBe(0);
    })->with([null, false]);

    it('is one report with a counter when it happens again', function () {
        $this->getJson('/api/crash-test/blue-shop/broken');
        $this->travel(2)->minutes();
        // Another site, the same error.
        $this->getJson('/api/crash-test/red-shop/broken');

        $report = onlyCrashReport();
        expect($report->times)->toBe(2)
            ->and($report->last_at->diffInMinutes($report->first_at, true))->toEqual(2);
    });

    it('is nothing when the answer is a refusal, a missing page or "try again"', function (string $path) {
        $this->getJson("/api/crash-test/{$path}");
        $this->getJson('/api/admin/crash-reports')->assertUnauthorized();

        expect(CrashReport::count())->toBe(0);
    })->with(['busy', 'missing', 'no-such-address']);

    it('shows a statement with question marks, never with its values', function () {
        $this->getJson('/api/crash-test/statement')->assertStatus(500);

        $event = onlyCrashReport()->event;
        expect($event['exception']['values'])->toHaveCount(1)
            ->and($event['exception']['values'][0]['value'])->toBe('SQLSTATE[HY000]: General error: 1 no such table: nothing_like_it')
            ->and($event['extra']['sql'])->toBe('select * from "nothing_like_it" where "username" = ? and "word" = ?')
            ->and(json_encode($event))->not->toContain('bob-the-customer')->not->toContain('hunter2');
    });

    it('keeps a word our code has at that place', function () {
        $this->getJson('/api/crash-test/quoted')->assertStatus(500);

        // The test file is no part of the panel's code on a server, but it is here.
        expect(onlyCrashReport()->event['exception']['values'][0]['value'])->toBe('Undefined array key "nothing_there"');
    });

    it('says which command failed and what it printed, without the names it was given', function () {
        Process::fake(fn () => Process::result(errorOutput: "useradd: account karlheinz is locked\n", exitCode: 9));

        $this->getJson('/api/crash-test/command')->assertStatus(500);

        $event = onlyCrashReport()->event;
        expect($event['extra']['operation'])->toBe([
            'feature' => 'system_user', 'op' => 'create', 'program' => 'useradd', 'exit_code' => 9, 'output' => 'useradd: account <argument> is locked',
        ])->and(json_encode($event))->not->toContain('karlheinz');
    });

    it('never passes on what a program of the site printed', function () {
        Process::fake(fn () => Process::result(output: 'Dear Ms Miller, your order 4711 is on its way', exitCode: 1));

        $this->getJson('/api/crash-test/site-command')->assertStatus(500);

        $event = onlyCrashReport()->event;
        expect($event['extra']['operation'])->toBe(['feature' => 'application', 'op' => 'deploy', 'program' => 'php', 'as_site_user' => true, 'exit_code' => 1])
            ->and(json_encode($event))->not->toContain('Miller');
    });

    it('changes nothing about the answer when noting it fails', function () {
        Schema::drop('crash_reports');

        $this->getJson('/api/crash-test/blue-shop/broken')->assertStatus(500)->assertJsonStructure(['message']);
    });
});

describe('a job', function () {
    it('that fails is noted once, with its name', function () {
        try {
            CrashingJob::dispatchSync();
        } catch (RuntimeException $e) {
            // The worker reports it as well.
            app(CrashReporter::class)->reported($e, new Request);
        }

        $report = onlyCrashReport();
        expect($report->kind)->toBe('job')->and($report->place)->toBe('CrashingJob')->and($report->times)->toBe(1)
            ->and($report->title)->toBe('RuntimeException: the job of <domain> broke');
    });

    it('that reports an error and goes on is noted, too', function () {
        CrashingJob::dispatchSync(true);

        expect(onlyCrashReport()->kind)->toBe('job');

        // After the job, an error belongs to nobody any more.
        app(CrashReporter::class)->reported(new RuntimeException('later'), new Request);
        expect(CrashReport::count())->toBe(1);
    });
});

describe('a command', function () {
    it('of ours that breaks is noted', function () {
        $this->mock(AvailableRelease::class)->shouldReceive('latest')->andReturnUsing(fn () => throw new RuntimeException('broken'));

        try {
            Artisan::call('panel:check-release');
        } catch (RuntimeException $e) {
            app(CrashReporter::class)->reported($e, new Request);
        }

        expect(onlyCrashReport()->kind)->toBe('command');
    });

    it('that somebody typed wrong is not', function () {
        try {
            Artisan::call('no:such-command');
        } catch (Throwable $e) {
            app(CrashReporter::class)->reported($e, new Request);
        }

        expect(CrashReport::count())->toBe(0);
    });

    it('that was killed is noted by its exit code, an ordinary failure is not', function () {
        app(CrashReporter::class)->scheduledCommandStopped("'/usr/bin/php8.4' 'artisan' applications:measure-sizes --stale=0", 1);
        expect(CrashReport::count())->toBe(0);

        app(CrashReporter::class)->scheduledCommandStopped("'/usr/bin/php8.4' 'artisan' applications:measure-sizes --stale=0", 137);
        $report = onlyCrashReport();
        expect($report->place)->toBe('applications:measure-sizes')->and($report->title)->toBe('ScheduledCommandStopped: exit code 137');

        // Its own process has told already.
        app(CrashReporter::class)->scheduledCommandStopped("'/usr/bin/php8.4' 'artisan' applications:measure-sizes --stale=0", 255);
        expect(CrashReport::count())->toBe(1);
    });
});

describe('a setup', function () {
    it('of a one-click app that fails says which app, step and reason', function () {
        Process::fake(['*' => Process::result(output: "Error: The site 'Blue Shop' could not be created.\nError establishing a database connection.", exitCode: 1)]);
        $application = Application::factory()->create(['site_type' => 'wordpress', 'name' => 'Blue Shop', 'domain' => 'shop.acme.example']);
        $result = app(ServerOps::class)->run(['runuser', '-u', 'karlheinz', '--', 'wp', 'core', 'install', '--url=shop.acme.example'], ['feature' => 'application', 'op' => 'installer.install_app']);

        app(CrashReporter::class)->siteSetupFailed($application, new ProvisioningFailedException('install_app', $result->reference, null));

        $report = onlyCrashReport();
        expect($report->kind)->toBe('setup')
            ->and($report->title)->toBe('SetupFailed: wordpress, step install_app')
            ->and($report->event['tags'])->toMatchArray(['app' => 'wordpress', 'step' => 'install_app'])
            // Nothing of the customer is in a fresh installation, so here the output helps.
            ->and($report->event['extra']['operation']['output'])->toBe("Error: The site '<site>' could not be created.\nError establishing a database connection.");
    });

    it('of a site with its own code is not our error', function (string $type) {
        $application = Application::factory()->create(['site_type' => $type]);

        app(CrashReporter::class)->siteSetupFailed($application, new ProvisioningFailedException('script', 'ref-1', null));

        expect(CrashReport::count())->toBe(0);
    })->with(['git', 'php', 'static']);

    it('that stopped because of the server itself is not our error either', function (string $reason) {
        app(CrashReporter::class)->installFailed('php', '8.5', null, $reason, 'ref-1');

        expect(CrashReport::count())->toBe(0);
    })->with(['no_space', 'network', 'apt_lock']);

    it('of PHP is noted once, although the job fails with it as well', function () {
        app(InstallTracker::class)->start('php', '8.5');
        app(InstallTracker::class)->fail('php', '8.5', null, 'package_not_found', 'ref-7');
        app(CrashReporter::class)->jobFailed('App\Jobs\InstallPhpVersion', new SettingOperationException('ref-7'));

        expect(onlyCrashReport()->title)->toBe('SetupFailed: php 8.5, reason package_not_found');
    });
});

it('notes a failed panel update with the end of its log', function () {
    $dir = storage_path('framework/testing/crash-update-'.getmypid());
    File::ensureDirectoryExists($dir);
    config(['panel_update.state_dir' => $dir]);
    $update = PanelUpdate::create(['user_id' => User::factory()->admin()->create()->id, 'status' => 'running', 'dry_run' => false, 'from_version' => '8.0.5', 'to_version' => '8.0.6', 'started_at' => now()]);
    File::put("{$dir}/update-{$update->id}.log", "==> migrate\nSQLSTATE[HY000]: no such table (Connection: sqlite, SQL: select * from x where mail = 'jane@acme.example')\ncurl https://panel.acme.example/api/health\n");
    File::put("{$dir}/update-{$update->id}.json", json_encode(['step' => 'migrate', 'status' => 'failed', 'reason' => 'migrate', 'rolled_back' => true]));
    $script = Mockery::mock(UpdateScript::class)->shouldReceive('statePath')->andReturn("{$dir}/update-{$update->id}.json")->getMock();
    app()->instance(UpdateScript::class, $script);

    app(PanelUpdateRunner::class)->reconcile($update);

    $report = onlyCrashReport();
    expect($report->kind)->toBe('update')
        ->and($report->title)->toBe('PanelUpdateFailed: 8.0.5 to 8.0.6, step migrate, back on the old version')
        ->and($report->event['extra']['log'])->toBe("==> migrate\nSQLSTATE[HY000]: no such table (…)\ncurl https://<domain>");

    // Asked again, the outcome is known already.
    app(PanelUpdateRunner::class)->reconcile($update->refresh());
    expect($report->refresh()->times)->toBe(1);
    File::deleteDirectory($dir);
});

describe('how much', function () {
    it('is limited to twenty different errors a day', function () {
        foreach (range(1, 20) as $i) {
            crashReportRow();
        }

        $this->getJson('/api/crash-test/blue-shop/broken');
        expect(CrashReport::count())->toBe(20);

        $this->travel(25)->hours();
        $this->getJson('/api/crash-test/blue-shop/broken');
        expect(CrashReport::count())->toBe(21);
    });

    it('is once a day for the same error, however often it happens', function () {
        $this->getJson('/api/crash-test/blue-shop/broken');
        $first = onlyCrashReport();
        $first->update(['sent_at' => now()]);

        $this->travel(3)->hours();
        $this->getJson('/api/crash-test/blue-shop/broken');
        $this->getJson('/api/crash-test/blue-shop/broken');

        $second = CrashReport::whereNull('sent_at')->sole();
        expect($second->times)->toBe(2)
            ->and($second->fingerprint)->toBe($first->fingerprint)
            ->and($second->send_after->equalTo($first->sent_at->addDay()))->toBeTrue();
    });
});

it('gives the same error the same number on every server', function () {
    $numbers = [];

    foreach ([['blue-shop', 'https://a.example'], ['kundenladen', 'https://b.example']] as [$site, $url]) {
        config(['app.url' => $url]);
        CrashReport::query()->delete();
        $this->getJson("/api/crash-test/{$site}/broken");
        $numbers[] = onlyCrashReport()->fingerprint;
    }

    expect($numbers[0])->toBe($numbers[1]);
});

it('has only these parts, so that a new one is a decision', function () {
    $this->getJson('/api/crash-test/statement');
    $event = onlyCrashReport()->event;

    expect(array_diff(array_keys($event), ['platform', 'level', 'release', 'environment', 'transaction', 'user', 'fingerprint', 'exception', 'tags', 'contexts', 'extra']))->toBe([])
        ->and(array_keys($event['user']))->toBe(['id'])
        ->and(array_keys($event['contexts']))->toBe(['server'])
        ->and(array_diff(array_keys($event['tags']), ['kind', 'stack', 'ubuntu', 'php', 'commit', 'step', 'reason', 'feature']))->toBe([]);

    foreach ($event['exception']['values'][0]['stacktrace']['frames'] as $frame) {
        expect(array_keys($frame))->toBe(['filename', 'lineno', 'function', 'in_app'])
            ->and($frame['filename'])->not->toStartWith('/');
    }
});
