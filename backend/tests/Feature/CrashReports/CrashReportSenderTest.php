<?php

use App\Console\Commands\SendCrashReports;
use App\Models\CrashReport;
use App\Models\PanelUpdate;
use App\Models\User;
use App\Services\CrashReports\CrashReports;
use App\Services\CrashReports\CrashReportSender;
use App\Services\Panel\PanelUpdateRunner;
use App\Services\Server\CentralTokenManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/*
 * Handing the noted errors in: only after a yes, exactly what the panel shows, and patiently.
 */

beforeEach(function () {
    $this->freezeSecond();
    config(['crash_reports.dsn' => 'https://abc123@reports.example.com/7']);
    app(CrashReports::class)->decide(true);
});

function sendCrashReports(): int
{
    return app(CrashReportSender::class)->send();
}

it('hands a report in, and keeps exactly what it sent', function () {
    Http::fake(['reports.example.com/*' => Http::response(['id' => 'x'])]);
    $report = crashReportRow(['times' => 3, 'first_at' => now()->subHour(), 'event' => ['level' => 'error', 'extra' => ['sql' => 'select ä/b']]]);

    expect(sendCrashReports())->toBe(1);

    $report->refresh();
    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) use ($report): bool {
        $lines = explode("\n", rtrim($request->body(), "\n"));

        expect($request->url())->toBe('https://reports.example.com/api/7/envelope/')
            ->and($request->header('X-Sentry-Auth')[0])->toContain('sentry_key=abc123')
            ->and($request->header('Content-Type')[0])->toBe('application/x-sentry-envelope')
            ->and($lines)->toHaveCount(3)
            ->and(json_decode($lines[0], true)['event_id'])->toBe($report->event_id)
            ->and(json_decode($lines[1], true))->toBe(['type' => 'event'])
            // Word for word what the administrator can read.
            ->and(json_decode($lines[2], true))->toBe($report->event);

        return true;
    });

    expect($report->sent_at->equalTo(now()))->toBeTrue()
        ->and($report->event['extra'])->toBe(['sql' => 'select ä/b', 'times' => 3, 'first' => now()->subHour()->toIso8601ZuluString()])
        ->and($report->event['event_id'])->toBe($report->event_id)
        ->and($report->event['timestamp'])->toBe(now()->toIso8601ZuluString());

    // Once.
    expect(sendCrashReports())->toBe(0);
});

it('sends nothing without a yes, and nothing from a white label', function (Closure $change) {
    Http::fake(['reports.example.com/*' => Http::response(['id' => 'x']), 'api.central.example/*' => Http::response(['data' => ['name' => 'Reseller One']])]);
    crashReportRow();
    $change();

    expect(sendCrashReports())->toBe(0)
        ->and(CrashReport::whereNull('sent_at')->count())->toBe(1);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'reports.example.com'));
})->with([
    'a no' => [fn () => DB::table('settings')->update(['crash_reports' => false])],
    'no answer' => [fn () => DB::table('settings')->update(['crash_reports' => null])],
    'no address' => [fn () => config(['crash_reports.dsn' => ''])],
    'a white label' => [function () {
        config(['central.url' => 'https://api.central.example']);
        app(CentralTokenManager::class)->store('central-token-for-tests');
    }],
]);

it('waits with a report until its time has come', function () {
    Http::fake(['*' => Http::response(['id' => 'x'])]);
    crashReportRow(['send_after' => now()->addHour()]);

    expect(CrashReportSender::due())->toBeFalse()->and(sendCrashReports())->toBe(0);

    $this->travel(61)->minutes();
    expect(CrashReportSender::due())->toBeTrue()->and(sendCrashReports())->toBe(1);
});

it('tries again later, each time later, and leaves the others alone meanwhile', function (Closure $answer) {
    Http::fake(['*' => $answer]);
    $first = crashReportRow();
    $second = crashReportRow();

    expect(sendCrashReports())->toBe(0)
        ->and($first->refresh()->attempts)->toBe(1)
        ->and($first->send_after->equalTo(now()->addMinutes(10)))->toBeTrue()
        ->and($second->refresh()->attempts)->toBe(0);

    $first->update(['attempts' => 12, 'send_after' => now()]);
    sendCrashReports();
    expect($first->refresh()->send_after->equalTo(now()->addDay()))->toBeTrue();
})->with([
    'nobody there' => [fn () => fn () => throw new ConnectionException('no way')],
    'broken' => [fn () => Http::response('', 502)],
    'the project is gone' => [fn () => Http::response('', 403)],
    'a move somewhere else' => [fn () => Http::response('', 302, ['Location' => 'https://elsewhere.example/'])],
]);

it('waits as long as it is asked to, but no longer than a day', function (string $asked, int $minutes) {
    Http::fake(['*' => Http::response('', 429, ['Retry-After' => $asked])]);
    $report = crashReportRow();
    sendCrashReports();

    expect($report->refresh()->send_after->equalTo(now()->addMinutes($minutes)))->toBeTrue();
})->with([['7200', 120], ['60', 10], ['9999999', 1440], ['nonsense', 10]]);

it('drops a report that is refused for what it is, and goes on with the next', function () {
    Http::fakeSequence()->push('', 400)->push(['id' => 'x']);
    crashReportRow(['title' => 'refused']);
    crashReportRow(['title' => 'fine']);

    expect(sendCrashReports())->toBe(1)->and(CrashReport::pluck('title')->all())->toBe(['fine']);
});

it('forgets what was sent after ninety days, and what could not be sent after seven', function () {
    Http::fake();
    crashReportRow(['title' => 'old', 'sent_at' => now()->subDays(91)]);
    crashReportRow(['title' => 'not so old', 'sent_at' => now()->subDays(89)]);
    crashReportRow(['title' => 'never got through', 'first_at' => now()->subDays(8), 'send_after' => now()->addHour()]);

    expect(CrashReportSender::due())->toBeTrue();
    // Also after a no: what was sent before must still go one day.
    DB::table('settings')->update(['crash_reports' => false]);
    sendCrashReports();

    expect(CrashReport::pluck('title')->all())->toBe(['not so old'])
        ->and(CrashReportSender::due())->toBeFalse();
});

describe('the scheduled command', function () {
    it('runs every five minutes, and only with a reason', function () {
        $event = collect(app(Schedule::class)->events())->sole(fn ($event) => str_contains((string) $event->command, 'crash-reports:send'));

        expect($event->expression)->toMatch('~^[0-4]-59/5 \* \* \* \*$~')
            ->and($event->filtersPass(app()))->toBeFalse();

        crashReportRow();
        expect($event->filtersPass(app()))->toBeTrue();
    });

    it('does not hold up the others while an update has not made the table yet', function () {
        Schema::drop('crash_reports');

        expect(SendCrashReports::due())->toBeFalse();
    });

    it('sends, and asks how an update ended that nobody watched', function () {
        Http::fake(['*' => Http::response(['id' => 'x'])]);
        crashReportRow();
        $running = PanelUpdate::create(['user_id' => User::factory()->admin()->create()->id, 'status' => 'running', 'dry_run' => false, 'from_version' => '8.0.5', 'to_version' => '8.0.6', 'started_at' => now()]);
        PanelUpdate::create(['user_id' => $running->user_id, 'status' => 'succeeded', 'dry_run' => false, 'from_version' => '8.0.4', 'to_version' => '8.0.5', 'started_at' => now()]);
        $this->mock(PanelUpdateRunner::class)->shouldReceive('reconcile')->once()->withArgs(fn (PanelUpdate $update): bool => $update->is($running))->andReturn($running);

        expect(SendCrashReports::due())->toBeTrue()
            ->and(Artisan::call('crash-reports:send'))->toBe(0)
            ->and(Artisan::output())->toContain('Sent: 1');
    });
});
