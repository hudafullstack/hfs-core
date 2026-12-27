<?php

use App\Actions\Server\Application\AddDomain;
use App\Actions\Server\Application\ApplyVhost;
use App\Actions\Server\Application\SetForceHttps;
use App\Enums\CertificateStatus;
use App\Enums\CertificateType;
use App\Enums\DomainType;
use App\Exceptions\Server\WebServer\SiteConfigBusyException;
use App\Jobs\IssueCertificate;
use App\Models\Application;
use App\Models\Certificate;
use App\Models\SystemUser;
use App\Models\User;
use App\Models\WebConfigurationRevision;
use App\Services\Server\WebConfig\WebConfigPublisher;
use App\Services\Server\WebServers\SiteConfigLock;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;

/*
 * Domains, certificates and Web Configuration write the same files. One at a time per site: an edit
 * accepted between a certificate's "active" and its vhost was replaced a moment later. The real job
 * and the real endpoints here; files in memory.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->actingAs(User::factory()->admin()->create());
    config(['server.web_server' => 'nginx', 'server.web_server_drivers.nginx.sites_available_dir' => '/etc/nginx/sites-available']);

    $owner = SystemUser::create(['username' => 'lockuser', 'home_path' => '/home/lockuser', 'shell' => '/bin/bash', 'sudo' => false]);
    $this->site = Application::forceCreate([
        'system_user_id' => $owner->id, 'name' => 'Shop', 'slug' => 'shop', 'domain' => 'shop.example.com', 'site_type' => 'php',
        'serving_profile' => 'php', 'php_version' => '8.4', 'web_root' => '/', 'status' => 'active',
    ]);
    $this->site->domains()->create(['domain' => 'shop.example.com', 'type' => DomainType::Primary]);

    $this->path = '/etc/nginx/sites-available/shop.conf';
    $this->disk = new ArrayObject;
    // Runs once, during the config test of whatever writes the vhost.
    $this->during = new ArrayObject;
    Process::fake(function ($process) {
        $args = $process->command[0] === 'sudo' ? array_slice($process->command, 2) : $process->command;

        if ($args === ['nginx', '-t'] && isset($this->during['do'])) {
            $do = $this->during['do'];
            unset($this->during['do']);
            $do();
        }

        if ($args[0] === 'cat') {
            return isset($this->disk[$args[1]]) ? Process::result($this->disk[$args[1]]) : Process::result(errorOutput: 'cat: No such file or directory', exitCode: 1);
        }

        if ($args[0] === 'tee') {
            $this->disk[$args[1]] = (string) $process->input;
        }

        if ($args[0] === 'rm') {
            unset($this->disk[end($args)]);
        }

        return Process::result(output: in_array('-enddate', $args, true) ? 'notAfter=Dec 31 23:59:59 2030 GMT' : '');
    });
    app(ApplyVhost::class)->execute($this->site);

    $this->edit = fn (string $line, array $more = []) => $this->putJson("/api/applications/{$this->site->id}/web-config", [
        'files' => [['path' => $this->path, 'contents' => str_replace('server {', "server {\n    # {$line}", $this->disk[$this->path])]],
    ] + $more);
    $this->certificate = fn (): Certificate => Certificate::create([
        'application_id' => $this->site->id, 'type' => CertificateType::LetsEncrypt, 'status' => CertificateStatus::Pending, 'domains' => ['shop.example.com'],
    ]);
});

it('takes no edit between a certificate becoming active and the vhost it writes', function () {
    config(['cache.default' => 'array']);
    $certificate = ($this->certificate)();
    $seen = [];
    $this->during['do'] = function () use ($certificate, &$seen) {
        $seen = [$certificate->fresh()->status, Cache::lock('site-config:'.$this->site->id, 5)->get()];
    };

    app()->call([new IssueCertificate($certificate->id), 'handle']);

    // Active already, and nobody else gets the lock before the vhost is live.
    expect($seen)->toBe([CertificateStatus::Active, false])
        ->and($certificate->fresh()->status)->toBe(CertificateStatus::Active)
        ->and(Cache::lock('site-config:'.$this->site->id, 5)->get())->toBeTrue();
});

it('keeps an edit saved while the certificate waited in the queue, and says why there is none', function () {
    $certificate = ($this->certificate)();
    $job = new IssueCertificate($certificate->id);
    $this->travel(11)->minutes();
    ($this->edit)('mine')->assertOk();

    app()->call([$job, 'handle']);

    expect($this->disk[$this->path])->toContain('# mine')
        ->and($this->site->fresh()->hasCustomVhost())->toBeTrue()
        ->and($certificate->fresh()->only(['status', 'reason']))->toBe(['status' => CertificateStatus::Failed, 'reason' => 'site_edited'])
        ->and($certificate->fresh()->message())->toBe(__('certificate.failed.site_edited'));

    // Asked again, knowing it: now the certificate wins.
    $certificate->update(['status' => CertificateStatus::Pending, 'reason' => null]);
    $this->travel(1)->minutes();
    app()->call([new IssueCertificate($certificate->id), 'handle']);

    expect($certificate->fresh()->status)->toBe(CertificateStatus::Active)
        ->and($this->disk[$this->path])->not->toContain('# mine');
});

it('refuses an edit that started from an older version of the vhost', function () {
    $opened = $this->getJson("/api/applications/{$this->site->id}/web-config")->assertOk()->json('web_config.current_revision_id');
    ($this->edit)('first', ['revision_id' => $opened])->assertOk();
    $live = $this->disk[$this->path];

    ($this->edit)('second', ['revision_id' => $opened])
        ->assertStatus(409)
        ->assertExactJson(['message' => __('web_config.errors.changed_meanwhile'), 'code' => 'changed_meanwhile']);
    expect($this->disk[$this->path])->toBe($live);

    ($this->edit)('third', ['revision_id' => WebConfigurationRevision::query()->max('id')])->assertOk();
    // A client that doesn't say is not refused.
    ($this->edit)('fourth')->assertOk();
});

it('does not promise a certificate where one could not be taken off', function (CertificateType $type, ?string $reason, bool $coming) {
    ($this->certificate)()->update(['type' => $type, 'reason' => $reason]);

    $this->getJson("/api/applications/{$this->site->id}")
        ->assertJsonPath('application.certificate_pending', $coming)
        ->assertJsonPath('application.web_config_waiting', $coming);
    $this->getJson("/api/applications/{$this->site->id}/web-config")->assertStatus($coming ? 409 : 200);
})->with([
    'being issued' => [CertificateType::LetsEncrypt, null, true],
    'removal not finished' => [CertificateType::LetsEncrypt, Certificate::REMOVING, false],
    'uploaded, removal of an older release not finished' => [CertificateType::Custom, null, false],
]);

it('answers busy and changes nothing while another change of the site runs', function () {
    config(['cache.default' => 'array']);
    $other = Cache::lock('site-config:'.$this->site->id, 60);
    $other->get();
    $before = $this->disk->getArrayCopy();

    foreach ([fn () => app(SiteConfigLock::class)->run($this->site, fn () => 'ran', wait: 0), fn () => app(SiteConfigLock::class)->run($this->site, fn () => app(ApplyVhost::class)->execute($this->site), wait: 0)] as $change) {
        expect($change)->toThrow(SiteConfigBusyException::class);
    }
    expect($this->disk->getArrayCopy())->toBe($before);

    $other->release();
    // Free again, also after a change that failed, and for a change within a change.
    expect(fn () => app(SiteConfigLock::class)->run($this->site, fn () => throw new RuntimeException('x')))->toThrow(RuntimeException::class);
    $certificate = ($this->certificate)();
    $certificate->update(['status' => CertificateStatus::Active, 'certificate_path' => '/etc/letsencrypt/live/shop/fullchain.pem', 'private_key_path' => '/etc/letsencrypt/live/shop/privkey.pem']);
    app(SetForceHttps::class)->execute($certificate->fresh(), true);

    expect($certificate->fresh()->force_https)->toBeTrue()
        ->and(Cache::lock('site-config:'.$this->site->id, 5)->get())->toBeTrue();
});

dataset('other writers', [
    'bot blocker' => [fn () => test()->putJson('/api/applications/'.test()->site->id.'/bot-blocker', ['policy' => 'block_training'])],
    '8G firewall' => [fn () => test()->putJson('/api/applications/'.test()->site->id.'/waf', ['enabled' => true, 'mode' => 'detect'])],
    'password protection' => [fn () => test()->putJson('/api/applications/'.test()->site->id.'/security', ['enabled' => true, 'username' => 'admin', 'password' => 'a-long-enough-password'])],
    'web root' => [fn () => test()->putJson('/api/applications/'.test()->site->id.'/web-root', ['web_root' => 'public'])],
]);

it('makes every other writer of the vhost wait its turn', function (Closure $change) {
    config(['cache.default' => 'array']);
    $this->app->bind(SiteConfigLock::class, fn () => new class extends SiteConfigLock
    {
        public function run(Application $application, callable $change, int $wait = 20): mixed
        {
            return parent::run($application, $change, 0);
        }
    });
    $other = Cache::lock('site-config:'.$this->site->id, 60);
    $other->get();
    $before = [$this->disk->getArrayCopy(), $this->site->fresh()->getAttributes()];

    $change()->assertStatus(503)->assertJsonPath('code', 'server_busy');

    expect([$this->disk->getArrayCopy(), $this->site->fresh()->getAttributes()])->toBe($before);
    $other->release();
})->with('other writers');

it('writes the vhost with what the change before it has switched on', function () {
    // Bound to the request before it had to wait; meanwhile the bot blocker was switched on.
    $stale = $this->site->fresh();
    $this->putJson("/api/applications/{$this->site->id}/bot-blocker", ['policy' => 'block_training'])->assertOk();
    $rules = array_filter(array_keys($this->disk->getArrayCopy()), fn (string $path) => str_ends_with($path, '/ai-bot-blocker.conf'));
    expect($rules)->not->toBeEmpty()->and($stale->ai_bot_policy)->not->toBe($this->site->fresh()->ai_bot_policy);

    app(AddDomain::class)->execute($stale, ['domain' => 'new.example.com', 'type' => 'alias']);

    expect(array_intersect($rules, array_keys($this->disk->getArrayCopy())))->toBe($rules);
});

it('gives the page a text and the number of that text', function () {
    $url = "/api/applications/{$this->site->id}/web-config";
    $first = $this->getJson($url)->assertOk()->json('web_config.current_revision_id');
    $saved = false;
    // Somebody saves after the files were read and before the version is.
    WebConfigurationRevision::retrieved(function () use (&$saved, $first) {
        if (! $saved) {
            $saved = true;
            app(WebConfigPublisher::class)->save($this->site->fresh(), [$this->path => "# theirs\n".$this->disk[$this->path]], null, startedFrom: $first);
        }
    });

    $page = $this->getJson($url)->assertOk()->json('web_config');

    expect($saved)->toBeTrue()
        ->and(collect($page['files'])->firstWhere('path', $this->path)['contents'])
        ->toBe(WebConfigurationRevision::query()->find($page['current_revision_id'])->files[$this->path]);
});
