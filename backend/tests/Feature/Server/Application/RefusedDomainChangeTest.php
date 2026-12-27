<?php

use App\Enums\DomainType;
use App\Models\ActivityLog;
use App\Models\Application;
use App\Models\ApplicationDomain;
use App\Models\ServerCapability;
use App\Models\SystemUser;
use App\Models\User;
use App\Services\Server\WebServers\WebServerManager;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Process;

/*
 * A domain change the web server refuses is taken back, on disk and in the database. The config
 * test reads the whole server, so another site's broken rule file refuses it too. The row used to
 * stay: the customer was told no, and the next change that succeeded put the domain live.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->home = sys_get_temp_dir().'/sv-oss-refused-'.getmypid();
    $this->shared = '/usr/local/lsws/conf/httpd_config.conf';

    config([
        'server.web_server_drivers.nginx.sites_available_dir' => '/etc/nginx/sites-available',
        'server.web_server_drivers.nginx.sites_dir' => '/etc/nginx/sites-enabled',
        'server.web_server_drivers.apache.sites_available_dir' => '/etc/apache2/sites-available',
        'server.web_server_drivers.apache.sites_dir' => '/etc/apache2/sites-enabled',
        'server.web_server_drivers.openlitespeed.shared_config' => $this->shared,
    ]);

    $systemUser = SystemUser::create(['username' => 'refuser', 'home_path' => $this->home, 'shell' => '/bin/bash', 'sudo' => false]);

    $this->application = Application::forceCreate([
        'system_user_id' => $systemUser->id,
        'name' => 'Shop', 'slug' => 'shop', 'domain' => 'shop.example.com',
        'site_type' => 'wordpress', 'serving_profile' => 'php', 'php_version' => '8.4',
        'web_root' => '/', 'status' => 'active',
    ]);
    $this->application->domains()->create(['domain' => 'shop.example.com', 'type' => DomainType::Primary]);
    $this->alias = $this->application->domains()->create([
        'domain' => 'www.example.com', 'type' => DomainType::Alias, 'dns_verified_at' => now(), 'dns_resolved_ip' => '192.0.2.1',
    ]);

    $this->disk = new ArrayObject([$this->shared => "listener Default {\n  address                 *:80\n  secure                  0\n}\n"]);
    $this->broken = new ArrayObject;
    fakeRefusingServer($this->disk, $this->broken);
});

/** Files live in `$disk`; `$broken['test']` refuses the config test, `$broken['reload']` the reload. */
function fakeRefusingServer(ArrayObject $disk, ArrayObject $broken, ?Closure $fails = null): void
{
    Process::fake(function ($process) use ($disk, $broken, $fails) {
        $args = $process->command[0] === 'sudo' ? array_slice($process->command, 2) : $process->command;
        $bin = basename($args[0] ?? '');
        $line = implode(' ', $args);

        if ($fails !== null && $fails($args)) {
            return Process::result(exitCode: 1, errorOutput: 'Input/output error');
        }

        if ($bin === 'cat') {
            return isset($disk[$args[1]])
                ? Process::result(output: $disk[$args[1]])
                : Process::result(exitCode: 1, errorOutput: "cat: {$args[1]}: No such file or directory");
        }

        if ($bin === 'tee') {
            $disk[$args[1]] = (string) $process->input;
        }

        if ($bin === 'cp' && isset($disk[$args[count($args) - 2]])) {
            $disk[end($args)] = $disk[$args[count($args) - 2]];
        }

        if ($bin === 'rm') {
            unset($disk[end($args)]);
        }

        // `$broken['test']`: true for every test, or the number of the one that is refused.
        if (isset($broken['test']) && (preg_match('/^(nginx -t|(apachectl|apache2ctl) (configtest|-t))/', $bin.' '.($args[1] ?? '')) || preg_match('#openlitespeed\S* -t#', $line))
            && ($broken['test'] === true || --$broken['test'] === 0)) {
            return Process::result(exitCode: 2, output: '[ERROR] broken.conf:1', errorOutput: '[ERROR] broken.conf:1');
        }

        if (str_contains($line, 'reload') || str_contains($line, 'lswsctrl')) {
            $broken['reloads'] = ($broken['reloads'] ?? 0) + 1;
        }

        if (isset($broken['reload']) && str_contains($line, 'reload')) {
            return Process::result(exitCode: 1, errorOutput: 'reload failed');
        }

        // No links, and no v7 folders: OpenLiteSpeed then registers the site in its shared file.
        if ($bin === 'test' && (($args[1] ?? '') === '-L' || str_contains($line, '-ols'))) {
            return Process::result(exitCode: 1);
        }

        if ($bin === 'ls' || $bin === 'find') {
            return Process::result(exitCode: 1, errorOutput: 'No such file or directory');
        }

        return Process::result();
    });
}

function refusedUrl(string $suffix = ''): string
{
    return '/api/applications/'.test()->application->id.'/domains'.$suffix;
}

/** The site is live with its alias before anything breaks. */
function siteIsLive(string $webServer): string
{
    // The recorded server decides, not the config.
    ServerCapability::create([
        'stack' => ['nginx' => 'lemp', 'apache' => 'lamp', 'openlitespeed' => 'ols'][$webServer],
        'web_server' => $webServer, 'capabilities' => ['php' => true], 'source' => 'installer', 'verified_at' => now(),
    ]);
    expect(app(WebServerManager::class)->driver()->name())->toBe($webServer);
    test()->actingAs(test()->admin)->putJson(refusedUrl('/'.test()->alias->id), ['type' => 'redirect', 'redirect_to' => 'https://old.example.com'])->assertOk();
    test()->putJson(refusedUrl('/'.test()->alias->id), ['type' => 'alias'])->assertOk();

    return app(WebServerManager::class)->driver()->configPath(test()->application);
}

/** Without the empty lines at the end: Laravel's fake process drops them from `cat`. */
function siteConfigs(ArrayObject $disk): array
{
    $files = array_filter($disk->getArrayCopy(), fn (string $path) => ! str_ends_with($path, '.panel-bak'), ARRAY_FILTER_USE_KEY);
    ksort($files);

    return array_map(rtrim(...), $files);
}

dataset('web servers', ['nginx', 'apache', 'openlitespeed']);

dataset('changes', [
    'add' => [fn () => test()->postJson(refusedUrl(), ['domain' => 'new.example.com', 'type' => 'alias'])],
    'change' => [fn () => test()->putJson(refusedUrl('/'.test()->alias->id), ['type' => 'redirect', 'redirect_to' => 'https://example.org'])],
    'remove' => [fn () => test()->deleteJson(refusedUrl('/'.test()->alias->id))],
]);

it('takes a refused change back everywhere', function (string $webServer, Closure $change) {
    $path = siteIsLive($webServer);
    expect($this->disk[$path])->toContain('www.example.com');

    if ($webServer === 'openlitespeed') {
        // The path this is about: the site is in the shared file, tested there before ApplyVhost tests.
        expect($this->disk[$this->shared])->toContain('www.example.com');
    }

    $files = siteConfigs($this->disk);
    $rows = ApplicationDomain::query()->orderBy('id')->get()->map->getRawOriginal()->map(fn ($row) => array_diff_key($row, ['updated_at' => 1]))->all();
    $logged = ActivityLog::count();

    $this->broken['test'] = true;
    $change()->assertStatus(500)
        ->assertJsonPath('code', 'web_server_config_refused')
        ->assertJsonPath('message', __('errors/web-server.config_refused'))
        ->assertJsonStructure(['reference', 'step'])->assertJsonPath('reason', null);

    expect(ApplicationDomain::query()->orderBy('id')->get()->map->getRawOriginal()->map(fn ($row) => array_diff_key($row, ['updated_at' => 1]))->all())->toEqual($rows)
        ->and(siteConfigs($this->disk))->toBe($files)
        ->and(ActivityLog::count())->toBe($logged);

    // Once the mistake is gone the same change goes through.
    unset($this->broken['test']);
    expect($change()->isSuccessful())->toBeTrue();
})->with('web servers')->with('changes');

it('keeps the change when only the reload failed, and says so', function (string $webServer) {
    $path = siteIsLive($webServer);
    $this->broken['reload'] = true;

    $this->postJson(refusedUrl(), ['domain' => 'new.example.com', 'type' => 'alias'])
        ->assertStatus(500)
        ->assertJsonPath('code', 'web_server_reload_failed');

    expect($this->disk[$path])->toContain('new.example.com')
        ->and($this->application->domains()->where('domain', 'new.example.com')->exists())->toBeTrue();
})->with(['nginx', 'apache']);

it('takes the name out of the shared file again when only the later test refuses it', function () {
    siteIsLive('openlitespeed');
    $files = siteConfigs($this->disk);
    // The first test, while the site is registered, passes.
    $this->broken['test'] = 2;

    $this->postJson(refusedUrl(), ['domain' => 'new.example.com', 'type' => 'alias'])->assertStatus(500)->assertJsonPath('step', 'test_config');

    expect(siteConfigs($this->disk))->toBe($files)
        ->and($this->disk[$this->shared])->toContain('www.example.com')->not->toContain('new.example.com');
});

it('writes nothing when it could not read what it would have to put back', function (string $webServer) {
    $path = siteIsLive($webServer);
    $files = siteConfigs($this->disk);
    fakeRefusingServer($this->disk, $this->broken, fn (array $args): bool => $args[0] === 'cat' && $args[1] === $path);

    $this->postJson(refusedUrl(), ['domain' => 'new.example.com', 'type' => 'alias'])->assertStatus(500)->assertJsonPath('step', 'read_config');

    expect(siteConfigs($this->disk))->toBe($files)
        ->and($this->application->domains()->where('domain', 'new.example.com')->exists())->toBeFalse();
})->with('web servers');

it('writes nothing on OpenLiteSpeed when the shared file could not be read', function () {
    siteIsLive('openlitespeed');
    $files = siteConfigs($this->disk);
    $reads = $writes = 0;
    // Only the first read fails; the refusal comes from the later config test.
    fakeRefusingServer($this->disk, $this->broken, function (array $args) use (&$reads, &$writes): bool {
        $writes += $args[0] === 'tee' ? 1 : 0;

        return $args[0] === 'cat' && $args[1] === $this->shared && ++$reads === 1;
    });
    $this->broken['test'] = 2;

    $this->postJson(refusedUrl(), ['domain' => 'new.example.com', 'type' => 'alias'])->assertStatus(500)->assertJsonPath('step', 'read_config');

    expect($writes)->toBe(0)
        ->and(siteConfigs($this->disk))->toBe($files)
        ->and($this->application->domains()->where('domain', 'new.example.com')->exists())->toBeFalse();
});

it('never reloads a configuration it could not put back, and says so', function (string $webServer) {
    $path = siteIsLive($webServer);
    $written = $this->disk[$path];
    $this->broken['reloads'] = 0;
    $this->broken['test'] = 1;
    // The change itself is written; both tries to write the old text fail.
    $writes = 0;
    fakeRefusingServer($this->disk, $this->broken, function (array $args) use ($path, &$writes): bool {
        return $args[0] === 'tee' && $args[1] === $path && ++$writes > 1;
    });

    $this->postJson(refusedUrl(), ['domain' => 'new.example.com', 'type' => 'alias'])
        ->assertStatus(500)
        ->assertJsonPath('code', 'web_server_config_not_restored')
        ->assertJsonPath('message', __('errors/web-server.config_not_restored'));

    expect($writes)->toBe(3)
        ->and($this->broken['reloads'])->toBe(0)
        ->and($this->disk[$path])->not->toBe($written)
        ->and($this->application->domains()->where('domain', 'new.example.com')->exists())->toBeFalse();
})->with(['nginx', 'apache']);

it('has the message in every language', function () {
    foreach (['en', 'es', 'de', 'fr', 'pt', 'ja', 'ru', 'hi'] as $locale) {
        foreach (['errors/web-server.config_refused', 'errors/web-server.config_not_restored', 'web_config.errors.changed_meanwhile', 'certificate.failed.site_edited'] as $key) {
            expect(trans()->hasForLocale($key, $locale))->toBeTrue("{$locale}: {$key}");
        }
    }
});
