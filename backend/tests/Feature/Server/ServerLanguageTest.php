<?php

use App\Enums\DomainType;
use App\Exceptions\Server\Application\ProvisioningFailedException;
use App\Models\Application;
use App\Models\ApplicationDomain;
use App\Models\SystemUser;
use App\Models\User;
use App\Services\Server\Firewall\UfwFirewall;
use App\Services\Server\ServerOps;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Process;

/*
 * A server set to German. sudo takes the language from /etc/default/locale, so every program the
 * panel asks answers in German, whatever the panel's own environment says. The answers are those of
 * a real Ubuntu 24.04 with language-pack-de.
 */
beforeEach(function () {
    config([
        'server.privilege.sudo' => true,
        'server.transient.attempts' => 1,
        'server.apt.lock_attempts' => 1,
        'server.web_server' => 'nginx',
        'server.web_server_drivers.nginx.sites_available_dir' => '/etc/nginx/sites-available',
        'server.web_server_drivers.nginx.sites_dir' => '/etc/nginx/sites-enabled',
    ]);

    $this->seed(PermissionSeeder::class);
    $this->actingAs(User::factory()->admin()->create());
    $this->user = SystemUser::create(['username' => 'deploy', 'home_path' => '/home/deploy', 'shell' => '/bin/bash', 'sudo' => false]);
    $this->disk = new ArrayObject(['/etc/nginx/sites-available/shop.conf' => "server {}\n"]);
    $this->ran = new ArrayObject;

    Process::fake(function ($process) {
        $this->ran[] = ['command' => $process->command, 'env' => $process->environment];
        $args = $process->command[0] === 'sudo' ? array_slice($process->command, 2) : $process->command;

        while (in_array($args[0], ['env', 'runuser'], true) || str_contains($args[0], '=')) {
            $args = array_slice($args, $args[0] === 'runuser' ? 4 : 1);
        }

        $path = $args[1] ?? '';
        $german = ($process->environment['LANGUAGE'] ?? null) !== 'C';

        if ($args[0] === 'tee') {
            $this->disk[$path] = (string) $process->input;
        }

        return match (true) {
            $args[0] === 'cat' && isset($this->disk[$path]) => Process::result(output: $this->disk[$path]),
            $args[0] === 'cat' => Process::result(exitCode: 1, errorOutput: "cat: {$path}: ".($german ? 'Datei oder Verzeichnis nicht gefunden' : 'No such file or directory')),
            $args[0] === 'ufw' => Process::result(output: $german
                ? "Status: Aktiv\nProtokollierung: on (low)\nVoreinstellung: deny (eingehend), allow (abgehend), disabled (gesendet)\n"
                : "Status: active\nLogging: on (low)\nDefault: deny (incoming), allow (outgoing), disabled (routed)\n"),
            $args[0] === 'apt-get' => Process::result(exitCode: 100, errorOutput: $german
                ? 'E: Sperre /var/lib/dpkg/lock-frontend konnte nicht erlangt werden. Sie wird von Prozess 1822 (python3) gehalten.'
                : 'E: Could not get lock /var/lib/dpkg/lock-frontend. It is held by process 1822 (python3)'),
            $args[0] === 'useradd' => Process::result(exitCode: 1, errorOutput: $german
                ? 'useradd: /etc/passwd konnte nicht gesperrt werden; versuchen Sie es später noch einmal.'
                : 'useradd: cannot lock /etc/passwd; try again later.'),
            $args[0] === 'git' => Process::result(exitCode: 128, errorOutput: ($german ? 'fatal: Authentifizierung fehlgeschlagen für' : 'fatal: Authentication failed for')." 'https://github.com/acme/shop.git/'"),
            default => Process::result(),
        };
    });
});

it('adds a domain', function () {
    $site = Application::forceCreate([
        'system_user_id' => $this->user->id, 'name' => 'Shop', 'slug' => 'shop', 'domain' => 'shop.example.com',
        'site_type' => 'wordpress', 'serving_profile' => 'php', 'php_version' => '8.4', 'web_root' => '/', 'status' => 'active',
    ]);
    $site->domains()->create(['domain' => 'shop.example.com', 'type' => DomainType::Primary]);

    $this->postJson("/api/applications/{$site->id}/domains", ['domain' => 'neu.example.com', 'type' => 'alias'])->assertSuccessful();

    expect(ApplicationDomain::where('domain', 'neu.example.com')->exists())->toBeTrue()
        ->and($this->disk['/etc/nginx/sites-available/shop.conf'])->toContain('neu.example.com');
});

it('saves the first SSH key of a user', function () {
    $this->postJson("/api/system-users/{$this->user->id}/ssh-keys", [
        'name' => 'Laptop', 'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIH6m9k1QdummyBASE64keyForTestingPurposesAXyz deploy@host',
    ])->assertSuccessful();

    expect($this->disk['/home/deploy/.ssh/authorized_keys'])->toContain('deploy@host');
});

it('sees that the firewall is on', function () {
    expect(app(UfwFirewall::class)->status())->toBe([
        'enabled' => true, 'default_policy' => ['incoming' => 'deny', 'outgoing' => 'allow'],
    ]);
});

it('knows a busy server from a broken one', function () {
    expect(app(ServerOps::class)->apt(['apt-get', 'install', '-y', 'php8.4-gd'])->busy)->toBeTrue()
        ->and(app(ServerOps::class)->run(['useradd', '-m', 'second'])->busy)->toBeTrue();
});

it('says that a repository could not be opened', function () {
    $fetch = app(ServerOps::class)->run(['runuser', '-u', 'deploy', '--', 'git', 'fetch', 'https://github.com/acme/shop.git']);

    expect(ProvisioningFailedException::fromResult('fetch', $fetch)->reason)->toBe('git_repository_unreachable');
});

it('asks in English without changing the command', function (array $command, array $env, array $ran, array $with) {
    app(ServerOps::class)->run($command, env: $env);

    expect($this->ran[0])->toBe(['command' => $ran, 'env' => $with]);
})->with([
    'a file' => [['cat', '/x'], [], ['sudo', '-n', 'cat', '/x'], ['LANGUAGE' => 'C']],
    'with its path' => [['/usr/bin/apt-cache', 'policy', 'x'], [], ['sudo', '-n', '/usr/bin/apt-cache', 'policy', 'x'], ['LANGUAGE' => 'C']],
    'as the owner' => [['runuser', '-u', 'deploy', '--', 'cat', '/x'], [], ['sudo', '-n', 'runuser', '-u', 'deploy', '--', 'cat', '/x'], ['LANGUAGE' => 'C']],
    'with variables of its own' => [['apt-get', 'update'], ['DEBIAN_FRONTEND' => 'noninteractive'], ['sudo', '-n', 'env', 'DEBIAN_FRONTEND=noninteractive', 'apt-get', 'update'], ['LANGUAGE' => 'C', 'DEBIAN_FRONTEND' => 'noninteractive']],
]);

it('leaves the language of a site\'s own programs alone', function (array $command) {
    app(ServerOps::class)->run($command);

    expect($this->ran[0]['env'])->toBe([]);
})->with([
    'a build' => [['runuser', '-u', 'deploy', '--', 'bash', '-c', 'npm run build && cat x']],
    'WP-CLI' => [['runuser', '-u', 'deploy', '--', 'php', '/usr/local/bin/wp', 'cat', 'find']],
    'a container' => [['docker', 'compose', 'up', '-d']],
    'the web server' => [['/usr/local/lsws/bin/lswsctrl', 'restart']],
]);
