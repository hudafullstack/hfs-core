<?php

use App\Models\Application;
use App\Models\CrashReport;
use App\Models\User;
use App\Services\CrashReports\CrashReports;

/*
 * A page of the interface that crashed, as a browser or the interface's server part tells it. Whatever
 * comes in, only the places in our own files and the cleaned message go on.
 */

beforeEach(function () {
    config(['crash_reports.dsn' => 'https://abc123@reports.example.com/7', 'app.frontend_url' => 'https://panel.acme.example']);
    app(CrashReports::class)->decide(true);
    $this->user = User::factory()->create(['name' => 'Jane Miller', 'username' => 'jane']);
    Application::factory()->create(['name' => 'blue-shop', 'slug' => 'blue-shop', 'domain' => 'shop.acme.example']);
});

/** @param  array<string, mixed>  $with */
function crashedPage(array $with = []): array
{
    return [
        'name' => 'TypeError',
        'message' => "Cannot read properties of undefined (reading 'version')",
        'stack' => implode("\n", [
            "TypeError: Cannot read properties of undefined (reading 'version')",
            '    at t (https://panel.acme.example/_next/static/chunks/0a1b2c.js:1:2345)',
            '    at async Object.load [as render] (https://panel.acme.example/_next/static/chunks/9f8e~7d.js:12:88)',
            '    at chrome-extension://abcdef/jane-miller.js:1:1',
            '    at https://panel.acme.example/_next/static/chunks/ffff.js:3:4',
        ]),
        'page' => '/applications/12/php?tab=jane',
        'side' => 'browser',
        ...$with,
    ];
}

it('is noted with the place in our files and the pattern of the page', function () {
    $this->actingAs($this->user)->postJson('/api/crash-reports/page', crashedPage())->assertNoContent();

    $report = CrashReport::sole();
    $error = $report->event['exception']['values'][0];

    expect($report->kind)->toBe('page')
        ->and($report->title)->toBe("TypeError: Cannot read properties of undefined (reading 'version')")
        ->and($report->place)->toBe('/applications/[id]/php')
        ->and($report->event['platform'])->toBe('javascript')
        ->and($report->event['tags']['side'])->toBe('browser')
        ->and($error['stacktrace']['frames'])->toBe([
            ['filename' => '_next/static/chunks/ffff.js', 'lineno' => 3, 'colno' => 4, 'function' => '?', 'in_app' => true],
            ['filename' => '_next/static/chunks/9f8e~7d.js', 'lineno' => 12, 'colno' => 88, 'function' => 'Object.load [as render]', 'in_app' => true],
            ['filename' => '_next/static/chunks/0a1b2c.js', 'lineno' => 1, 'colno' => 2345, 'function' => 't', 'in_app' => true],
        ])
        ->and(json_encode($report->event))->not->toContain('acme')->not->toContain('jane');
});

it('reads the stacks of other browsers and of the server part', function (string $line, array $frame) {
    $this->actingAs($this->user)->postJson('/api/crash-reports/page', crashedPage(['stack' => $line]));

    expect(CrashReport::sole()->event['exception']['values'][0]['stacktrace']['frames'][0])->toMatchArray($frame);
})->with([
    'Firefox' => ['render@https://panel.acme.example/_next/static/chunks/a1.js:1:77', ['filename' => '_next/static/chunks/a1.js', 'colno' => 77, 'function' => 'render']],
    'Safari, without a name' => ['@https://panel.acme.example/_next/static/chunks/a1.js:1:77', ['function' => '?']],
    'the server' => ['    at DashboardPage (/var/www/panel/frontend/.next/standalone/.next/server/chunks/ssr/[root-of-the-server]__0a._.js:2:9)', ['filename' => '.next/server/chunks/ssr/[root-of-the-server]__0a._.js', 'lineno' => 2, 'function' => 'DashboardPage']],
]);

it('keeps names from the code and drops values', function (array $crash, string $title) {
    $this->actingAs($this->user)->postJson('/api/crash-reports/page', crashedPage($crash));

    expect(CrashReport::sole()->title)->toBe($title);
})->with([
    [['message' => 'e.data.map is not a function'], 'TypeError: e.data.map is not a function'],
    [['message' => "undefined is not an object (evaluating 'a.b.c')"], "TypeError: undefined is not an object (evaluating 'a.b.c')"],
    [['name' => 'ReferenceError', 'message' => "Cannot access 'lang' before initialization"], "ReferenceError: Cannot access 'lang' before initialization"],
    // A domain as a key is a value.
    [['message' => "Cannot read properties of undefined (reading 'kundin.example')"], "TypeError: Cannot read properties of undefined (reading '<domain>')"],
    [['name' => 'Error', 'message' => "No site called 'kundin'"], "Error: No site called '<value>'"],
    [['name' => 'Error', 'message' => 'Minified React error #418; visit https://react.dev/errors/418?args[]=Jane+Miller for the full message'], 'Error: Minified React error #418; visit https://react.dev/errors/418 for the full message'],
    [['name' => 'An Error of Jane', 'message' => 'blue-shop is down'], 'Error: <site> is down'],
]);

it('reduces the page to its pattern', function (string $page, string $place) {
    $this->actingAs($this->user)->postJson('/api/crash-reports/page', crashedPage(['page' => $page]));

    expect(CrashReport::sole()->place)->toBe($place);
})->with([
    ['/applications/[application]/php', '/applications/[application]/php'],
    ['/(app)/databases/[database]', '/(app)/databases/[database]'],
    ['/applications/blue-shop', '/applications/[id]'],
    ['/admin/error-logs#jane', '/admin/error-logs'],
    ['/files/Jane Miller/Invoice.pdf', '/files/[id]/[id]'],
    ['', '/'],
]);

it('says the same whether crash reports are on or off', function () {
    app(CrashReports::class)->decide(false);
    $this->actingAs($this->user)->postJson('/api/crash-reports/page', crashedPage())->assertNoContent();

    expect(CrashReport::count())->toBe(0);
});

it('is taken from signed-in users only, and in a form it knows', function () {
    $this->postJson('/api/crash-reports/page', crashedPage())->assertUnauthorized();
    $this->actingAs($this->user)->postJson('/api/crash-reports/page', ['name' => ['a'], 'stack' => str_repeat('x', 20001), 'side' => 'moon'])
        ->assertJsonValidationErrors(['name', 'stack', 'side']);

    expect(CrashReport::count())->toBe(0);
});

it('cannot use up the whole day', function () {
    foreach (range(1, 7) as $i) {
        crashReportRow(['kind' => 'page']);
    }

    CrashReport::query()->limit(2)->delete();
    $this->actingAs($this->user)->postJson('/api/crash-reports/page', crashedPage())->assertNoContent();
    expect(CrashReport::where('title', 'like', 'TypeError: Cannot%')->exists())->toBeFalse();
});

it('is limited per user', function () {
    foreach (range(1, 5) as $i) {
        $this->actingAs($this->user)->postJson('/api/crash-reports/page', crashedPage())->assertNoContent();
    }

    $this->actingAs($this->user)->postJson('/api/crash-reports/page', crashedPage())->assertTooManyRequests();
});
