<?php

use App\Models\ActivityLog;
use App\Models\CrashReport;
use App\Models\User;
use App\Services\CrashReports\CrashReports;
use App\Services\Server\CentralTokenManager;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * The administrator's say over crash reports: asked once, nothing sent before a yes, and on a white label
 * neither asked nor shown.
 */

beforeEach(function () {
    config(['crash_reports.dsn' => 'https://abc123@reports.example.com/7']);
    $this->admin = User::factory()->admin()->create();
});

/** The panel belongs to a Central that answers with this name; null: it does not answer. */
function centralNames(?string $name): void
{
    config(['central.url' => 'https://api.central.example']);
    app(CentralTokenManager::class)->store('central-token-for-tests');
    Cache::flush();
    Http::fake(['api.central.example/*' => $name === null ? Http::response('', 503) : Http::response(['data' => ['name' => $name]])]);
}

it('has no answer until somebody gives one', function () {
    $this->actingAs($this->admin)->getJson('/api/admin/crash-reports/setting')
        ->assertOk()
        ->assertExactJson(['crash_reports' => ['offered' => true, 'enabled' => null, 'decided_at' => null, 'sent' => 0]]);

    expect(app(CrashReports::class)->enabled())->toBeFalse()
        ->and(app(CrashReports::class)->panelId())->toBeNull();
});

it('takes a yes, remembers when, gives the panel a random number and logs it', function () {
    $this->actingAs($this->admin)->putJson('/api/admin/crash-reports/setting', ['enabled' => true])
        ->assertOk()
        ->assertJsonPath('crash_reports.enabled', true)
        ->assertJsonPath('crash_reports.decided_at', now()->format('d-m-Y H:i:s'));

    expect(app(CrashReports::class)->enabled())->toBeTrue()
        ->and(app(CrashReports::class)->panelId())->toMatch('/^[0-9a-f-]{36}$/')
        ->and(ActivityLog::where('action', 'crash_reports_enabled')->where('user_id', $this->admin->id)->exists())->toBeTrue();
});

it('takes a no, and drops what was waiting to be sent', function () {
    app(CrashReports::class)->decide(true);
    $number = app(CrashReports::class)->panelId();
    $sent = crashReportRow(['sent_at' => now()]);
    crashReportRow();

    $this->actingAs($this->admin)->putJson('/api/admin/crash-reports/setting', ['enabled' => false])
        ->assertOk()
        ->assertJsonPath('crash_reports.enabled', false)
        ->assertJsonPath('crash_reports.sent', 1);

    expect(CrashReport::pluck('id')->all())->toBe([$sent->id])
        ->and(ActivityLog::where('action', 'crash_reports_disabled')->exists())->toBeTrue()
        // The same number after a later yes, so that the panel isn't counted twice.
        ->and(app(CrashReports::class)->panelId())->toBe($number);
});

it('keeps the day of the first answer when the same one comes again', function () {
    $this->freezeSecond();
    $this->actingAs($this->admin)->putJson('/api/admin/crash-reports/setting', ['enabled' => true])->assertOk();
    $day = now()->format('d-m-Y H:i:s');
    $this->travel(2)->days();

    $this->putJson('/api/admin/crash-reports/setting', ['enabled' => true])->assertOk()->assertJsonPath('crash_reports.decided_at', $day);
    expect(ActivityLog::where('action', 'crash_reports_enabled')->count())->toBe(1);
});

it('lists every report that was sent, page by page', function () {
    foreach (range(1, 60) as $i) {
        crashReportRow(['title' => "error {$i}", 'sent_at' => now(), 'last_at' => now()->subMinutes($i)]);
    }

    $this->actingAs($this->admin)->getJson('/api/admin/crash-reports')
        ->assertJsonCount(50, 'crash_reports.reports')
        ->assertJsonPath('crash_reports.reports.0.title', 'error 1')
        ->assertJsonPath('meta', ['current_page' => 1, 'per_page' => 50, 'total' => 60, 'last_page' => 2]);
    $this->getJson('/api/admin/crash-reports?page=2')
        ->assertJsonCount(10, 'crash_reports.reports')
        ->assertJsonPath('crash_reports.reports.9.title', 'error 60');
});

it('refuses an answer that is neither yes nor no', function (array $body) {
    $this->actingAs($this->admin)->putJson('/api/admin/crash-reports/setting', $body)
        ->assertJsonValidationErrors('enabled');

    expect(app(CrashReports::class)->answer())->toBeNull();
})->with([[[]], [['enabled' => null]], [['enabled' => 'perhaps']]]);

it('is for administrators only', function () {
    $this->seed(PermissionSeeder::class);
    $user = User::factory()->create();
    grantPermission($user, 'setting', view: true, manage: true);

    $this->actingAs($user)->getJson('/api/admin/crash-reports')->assertForbidden();
    $this->actingAs($user)->getJson('/api/admin/crash-reports/setting')->assertForbidden();
    $this->actingAs($user)->putJson('/api/admin/crash-reports/setting', ['enabled' => true])->assertForbidden();
});

it('keeps an answer that Central gives for the panel out', function () {
    centralNames('ServerAvatar');

    $this->withHeader('Authorization', 'Bearer central-token-for-tests')
        ->putJson('/api/admin/crash-reports/setting', ['enabled' => true])
        ->assertForbidden();

    expect(app(CrashReports::class)->answer())->toBeNull();
});

it('lists what was sent, word for word, newest first', function () {
    app(CrashReports::class)->decide(true);
    crashReportRow(['title' => 'older', 'last_at' => now()->subDay(), 'sent_at' => now()->subDay()]);
    crashReportRow(['title' => 'newer', 'event' => ['exception' => ['values' => [['type' => 'TypeError']]]]]);

    $this->actingAs($this->admin)->getJson('/api/admin/crash-reports')
        ->assertOk()
        ->assertJsonPath('crash_reports.panel_id', app(CrashReports::class)->panelId())
        ->assertJsonPath('crash_reports.keep_days', 90)
        ->assertJsonPath('crash_reports.reports.0.title', 'newer')
        ->assertJsonPath('crash_reports.reports.0.sent_at', null)
        ->assertJsonPath('crash_reports.reports.0.event.exception.values.0.type', 'TypeError')
        ->assertJsonPath('crash_reports.reports.1.title', 'older');
});

describe('a white label', function () {
    it('is neither asked nor told, whatever was answered before', function () {
        app(CrashReports::class)->decide(true);
        centralNames('Reseller One');

        $this->actingAs($this->admin)->getJson('/api/admin/crash-reports/setting')
            ->assertOk()
            ->assertExactJson(['crash_reports' => ['offered' => false, 'enabled' => null, 'decided_at' => null, 'sent' => 0]]);
        $this->actingAs($this->admin)->getJson('/api/admin/crash-reports')->assertNotFound();
        $this->actingAs($this->admin)->putJson('/api/admin/crash-reports/setting', ['enabled' => true])->assertNotFound();

        expect(app(CrashReports::class)->enabled())->toBeFalse();
    });

    it('is assumed while Central has not said whose name the panel carries', function () {
        app(CrashReports::class)->decide(true);
        centralNames(null);

        expect(app(CrashReports::class)->offered())->toBeFalse();
    });

    it('is not a panel that is connected to Central under our own name', function (string $name) {
        app(CrashReports::class)->decide(true);
        centralNames($name);

        expect(app(CrashReports::class)->enabled())->toBeTrue();
    })->with(['ServerAvatar', 'ServerAvatar Central']);
});

it('has nothing to offer without a usable address', function (string $dsn) {
    config(['crash_reports.dsn' => $dsn]);
    app(CrashReports::class)->decide(true);

    expect(app(CrashReports::class)->offered())->toBeFalse()
        ->and(app(CrashReports::class)->enabled())->toBeFalse();
})->with(['', 'not an address', 'http://abc@reports.example.com/7', 'https://reports.example.com/7', 'https://abc@reports.example.com/', 'https://abc@reports.example.com/core']);

it('reads the address of the receiving project', function (string $dsn, string $url) {
    config(['crash_reports.dsn' => $dsn]);

    expect(app(CrashReports::class)->address())->toBe(['url' => $url, 'key' => 'abc123']);
})->with([
    ['https://abc123@reports.example.com/7', 'https://reports.example.com/api/7/envelope/'],
    ['https://abc123@reports.example.com:8443/7', 'https://reports.example.com:8443/api/7/envelope/'],
    ['https://abc123@example.com/glitchtip/12', 'https://example.com/glitchtip/api/12/envelope/'],
]);

it('is taken out of the database again by the migration', function () {
    $migration = require database_path('migrations/2026_12_27_000002_create_crash_reports_table.php');
    $migration->down();

    expect(DB::getSchemaBuilder()->hasTable('crash_reports'))->toBeFalse()
        ->and(DB::getSchemaBuilder()->hasColumn('settings', 'crash_reports'))->toBeFalse()
        ->and(DB::getSchemaBuilder()->hasColumn('settings', 'activity_retention_months'))->toBeTrue();

    $migration->up();
    expect(DB::getSchemaBuilder()->hasTable('crash_reports'))->toBeTrue();
});
