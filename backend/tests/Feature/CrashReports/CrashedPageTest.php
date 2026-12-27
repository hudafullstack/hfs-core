<?php

use App\Models\Application;
use App\Models\CrashReport;
use App\Models\User;
use App\Services\CrashReports\CrashReports;
use Illuminate\Support\Facades\File;

/*
 * A page of the interface that crashed, as a browser or the interface's server part tells it. Whatever
 * comes in, only the places in our own files and the cleaned message go on.
 */

beforeEach(function () {
    config(['crash_reports.dsn' => 'https://abc123@reports.example.com/7', 'app.frontend_url' => 'https://panel.acme.example']);
    app(CrashReports::class)->decide(true);
    $this->user = User::factory()->create(['name' => 'Jane Miller', 'username' => 'jane']);

    // An interface as it lies on a server: its pages and its files.
    $this->interface = storage_path('framework/testing/crash-interface-'.getmypid());
    config(['crash_reports.interface' => $this->interface]);
    $built = $this->interface.'/.next/standalone/.next/';

    foreach (['static/chunks/0a1b2c.js', 'static/chunks/9f8e~7d.js', 'static/chunks/ffff.js', 'static/chunks/a1.js', 'server/chunks/ssr/[root-of-the-server]__0a._.js'] as $file) {
        File::ensureDirectoryExists(dirname($built.$file));
        File::put($built.$file, '');
    }

    File::put($built.'static/chunks/0a1b2c.js', 'let lang,de;function t(e){return e.data.map(x=>x.version)+a.b.c}');

    File::put($built.'app-path-routes-manifest.json', json_encode([
        '/(app)/applications/[application]/page' => '/applications/[application]', '/(app)/applications/[application]/php/page' => '/applications/[application]/php',
        '/(app)/databases/[database]/page' => '/databases/[database]', '/admin/error-logs/page' => '/admin/error-logs', '/page' => '/',
    ]));
    Application::factory()->create(['name' => 'blue-shop', 'slug' => 'blue-shop', 'domain' => 'shop.acme.example']);
});

afterEach(fn () => File::deleteDirectory($this->interface));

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
        ->and($report->place)->toBe('/applications/[application]/php')
        ->and($report->event['platform'])->toBe('javascript')
        ->and($report->event['tags']['side'])->toBe('browser')
        ->and($error['stacktrace']['frames'])->toBe([
            ['filename' => '_next/static/chunks/ffff.js', 'lineno' => 3, 'colno' => 4, 'function' => '?', 'in_app' => true],
            ['filename' => '_next/static/chunks/9f8e~7d.js', 'lineno' => 12, 'colno' => 88, 'function' => 'async Object.load [as render]', 'in_app' => true],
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
    // What doesn't stand in the file that crashed was not said by our code.
    [['name' => 'ReferenceError', 'message' => 'BertaSchmidtHauptstrasse5Berlin is not defined'], 'ReferenceError: <value> is not defined'],
    [['message' => "Cannot read properties of undefined (reading 'BertaSchmidt')"], "TypeError: Cannot read properties of undefined (reading '<value>')"],
    [['message' => 'data.de is not a function'], 'TypeError: <domain> is not a function'],
    [['message' => 'e.data.map is not a function', 'stack' => null], 'TypeError: <domain> is not a function'],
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
    ['/applications/blue-shop', '/applications/[application]'],
    ['/databases/7/?name=jane', '/databases/[database]'],
    ['/admin/error-logs#jane', '/admin/error-logs'],
    // No page of ours.
    ['/files/Jane Miller/Invoice.pdf', '[page]'],
    ['/berta-hauptstrasse/schmidt-gmbh', '[page]'],
    ['/databases/7/8/9', '[page]'],
    ['', '/'],
]);

it('is no way to write to us', function () {
    $this->actingAs($this->user)->postJson('/api/crash-reports/page', [
        'name' => 'BertaSchmidtHauptstrasse5',
        'message' => 'Call Berta Schmidt, 0151 23456789',
        'stack' => implode("\n", [
            '    at Berta Schmidt lives here (https://a.example/_next/static/chunks/a1.js:1:1)',
            'bertaSchmidt@https://a.example/_next/static/chunks/a1.js:1:2',
            // No file of ours.
            'x@https://a.example/_next/static/schmidt/berta-schmidt.js:1:3',
            'x@https://a.example/_next/static/chunks/../../../../../etc/passwd.js:1:4',
        ]),
        'page' => '/berta-hauptstrasse/schmidt-gmbh',
    ])->assertNoContent();

    $event = CrashReport::sole()->event;
    $error = $event['exception']['values'][0];
    expect($error['type'])->toBe('Error')
        ->and(array_column($error['stacktrace']['frames'], 'function'))->toBe(['?', '?'])
        ->and(array_column($error['stacktrace']['frames'], 'colno'))->toBe([2, 1])
        ->and(mb_strtolower(json_encode($event)))->not->toContain('berta')->not->toContain('schmidt')->not->toContain('23456789');
});

it('does not keep the panel busy with a stack or a message made for that', function (array $crash) {
    $began = microtime(true);
    $this->actingAs($this->user)->postJson('/api/crash-reports/page', crashedPage($crash))->assertNoContent();

    expect(microtime(true) - $began)->toBeLessThan(2.0);
})->with([
    'one line without an end' => [['stack' => str_repeat('a', 20000)]],
    'nothing but @' => [['stack' => str_repeat('a@', 10000)]],
    'half a file, often' => [['stack' => str_repeat('/_next/static/a', 1300)]],
    'at, often' => [['stack' => 'at '.str_repeat('a ', 9900)]],
    'colons' => [['message' => str_repeat('a:', 1000)]],
    'dots' => [['message' => str_repeat('a.', 1000)]],
    'slashes' => [['message' => str_repeat('a/', 1000)]],
    'ats' => [['message' => str_repeat('a@a', 660)]],
    'hyphens' => [['message' => str_repeat('a-', 1000)]],
    'quotes' => [['message' => str_repeat("'", 2000)]],
    'brackets' => [['message' => str_repeat('[', 2000)]],
    'keys' => [['message' => str_repeat('password=', 220)]],
    'backslashes' => [['message' => str_repeat('A\\', 660)]],
    'digits' => [['message' => str_repeat('1.1.', 500)]],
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

it('cannot use up the whole day, and one user not the share of the others', function () {
    foreach (range(1, 4) as $i) {
        $this->actingAs($this->user)->postJson('/api/crash-reports/page', crashedPage(['message' => 'is broken '.str_repeat('a ', $i)]))->assertNoContent();
    }

    expect(CrashReport::count())->toBe(2);

    foreach (range(5, 9) as $i) {
        $this->actingAs(User::factory()->create())->postJson('/api/crash-reports/page', crashedPage(['message' => 'is broken '.str_repeat('a ', $i)]))->assertNoContent();
    }

    expect(CrashReport::count())->toBe(5);

    // One that is known already is only counted.
    $this->actingAs($this->user)->postJson('/api/crash-reports/page', crashedPage(['message' => 'is broken a ']))->assertNoContent();
    expect(CrashReport::count())->toBe(5)->and(CrashReport::max('times'))->toBe(2);
});

it('is limited per user', function () {
    foreach (range(1, 5) as $i) {
        $this->actingAs($this->user)->postJson('/api/crash-reports/page', crashedPage())->assertNoContent();
    }

    $this->actingAs($this->user)->postJson('/api/crash-reports/page', crashedPage())->assertTooManyRequests();
});
