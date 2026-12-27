<?php

use App\Actions\Server\Application\RemoveCertificate;
use App\Enums\CertificateStatus;
use App\Enums\CertificateType;
use App\Enums\DomainType;
use App\Exceptions\Server\Application\ProvisioningFailedException;
use App\Http\Resources\ApplicationResource;
use App\Jobs\CheckContainer;
use App\Models\Certificate;
use App\Models\User;
use App\Services\Recipes\RecipeRegistry;
use App\Services\Server\Applications\ContainerSupervisor;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

require_once __DIR__.'/../../../Support/Recipes/RecipeTestSupport.php';

/*
 * A change the server refuses is taken back, and the person who asked hears why. Every way that let the
 * failure through answered "Server Error": seen on a live server with a domain change of a slow app.
 */
beforeEach(function () {
    recipeSetup();
    config(['recipes.path' => resource_path('recipes')]);
    app(RecipeRegistry::class)->flush();
    $this->seed(PermissionSeeder::class);

    $this->site = recipeInstall(recipeSite('gitea', ['docker_secrets' => []]));
    $this->site->forceFill(['status' => 'active', 'container_status' => 'running'])->save();
    $this->site->domains()->create(['domain' => 'example.test', 'type' => DomainType::Primary]);
    $this->new = $this->site->domains()->create(['domain' => 'new.test', 'type' => DomainType::Alias]);

    // The compose file on disk is the stored one; `$failing` names the command that is refused.
    $this->box = function (string $failing = ''): void {
        $disk = (string) $this->site->fresh()->compose;
        Process::fake(function ($process) use (&$disk, $failing) {
            $line = implode(' ', (array) $process->command);
            if (str_contains($line, 'tee ') && str_ends_with($line, '/compose.yml')) {
                $disk = (string) $process->input;
            }

            return match (true) {
                $failing !== '' && str_contains($line, $failing) => Process::result(exitCode: 1, errorOutput: 'refused'),
                str_contains($line, 'cat ') && str_ends_with($line, '/compose.yml') => Process::result(output: $disk),
                str_contains($line, 'cat ') => Process::result(exitCode: 1, errorOutput: 'No such file'),
                default => Process::result(),
            };
        });
    };

    $this->refuse = function (ProvisioningFailedException $why): void {
        ($this->box)();
        $containers = Mockery::mock(ContainerSupervisor::class)->makePartial();
        $containers->shouldReceive('apply')->andThrow($why);
        app()->instance(ContainerSupervisor::class, $containers);
    };

    $this->promote = fn (string $language = 'en') => $this->actingAs(User::factory()->admin()->create())
        ->withHeader('Accept-Language', $language)
        ->postJson("/api/applications/{$this->site->id}/domains/{$this->new->id}/primary");
});

it('says why a container app keeps its domain', function (string $language) {
    ($this->refuse)(new ProvisioningFailedException('verify_serving', 'slow-reference', 'container_not_answering'));
    Exceptions::fake();

    ($this->promote)($language)
        ->assertStatus(500)
        ->assertJsonPath('message', __('errors/application.primary_domain_unchanged', [
            'reason' => __('application.failure_reason.container_not_answering', [], $language),
        ], $language))
        ->assertJsonPath('code', 'server_operation_failed')
        ->assertJsonPath('step', 'verify_serving')
        ->assertJsonPath('reason', 'container_not_answering')
        ->assertJsonPath('reference', 'slow-reference');

    expect($this->site->fresh()->domain)->toBe('example.test')
        ->and($this->new->fresh()->type)->toBe(DomainType::Alias);
    // Still in the panel's own error log.
    Exceptions::assertReported(ProvisioningFailedException::class);
})->with(['en', 'de', 'ja']);

it('names the step when there is no reason, as with a refused web server configuration', function () {
    ($this->box)('nginx -t');
    $containers = Mockery::mock(ContainerSupervisor::class)->makePartial();
    $containers->shouldReceive('apply');
    app()->instance(ContainerSupervisor::class, $containers);

    $answer = ($this->promote)()->assertStatus(500)->json();

    expect($answer['message'])->toBe('The primary domain was not changed. The change failed at the "test_config" step.')
        ->and($answer['reason'])->toBeNull()
        ->and($answer['reference'])->not->toBeEmpty()
        ->and($this->site->fresh()->domain)->toBe('example.test');
});

it('shows what the compose check found in a file that is no longer accepted', function () {
    // Written before the rules became stricter. The site runs on; only nothing recreates it from this file.
    $disk = (string) $this->site->compose;
    $written = 0;
    Process::fake(function ($process) use ($disk, &$written) {
        $args = (array) $process->command;
        $file = str_ends_with(implode(' ', $args), '/compose.yml');
        $written += in_array('tee', $args, true) && $file ? 1 : 0;

        return match (true) {
            in_array('cat', $args, true) && $file => Process::result(output: $disk),
            in_array('config', $args, true) => Process::result(output: (string) json_encode(['name' => 'sv-app-1', 'services' => ['server' => [
                'image' => 'gitea/gitea:28', 'sysctls' => ['net.core.somaxconn' => '1024'],
                'ports' => [['mode' => 'ingress', 'host_ip' => '127.0.0.1', 'target' => 3000, 'published' => (string) $this->site->app_port, 'protocol' => 'tcp']],
            ]]])),
            default => Process::result(),
        };
    });
    $check = __('errors/application.compose_forbidden.sysctls', ['service' => 'server']);

    ($this->promote)()->assertStatus(500)
        ->assertJsonPath('step', 'compose_invalid')
        ->assertJsonPath('message', 'The primary domain was not changed. '.$check);
    expect($written)->toBe(0)
        ->and($this->site->fresh()->only(['domain', 'compose']))->toBe(['domain' => 'example.test', 'compose' => $disk]);

    // The same sentence where a queued Pull and redeploy leaves it, not "application.failure_reason.Service …".
    $this->site->forceFill(['failed_step' => 'compose_invalid', 'failed_reason' => $check])->save();
    $shown = fn (): ?string => ApplicationResource::make($this->site->fresh())->toArray(Request::create('/'))['failed_reason_title'];
    expect($shown())->toBe($check);

    // A code nobody has put into words: the page falls back to the step.
    $this->site->forceFill(['failed_reason' => 'not_a_known_code'])->save();
    expect($shown())->toBeNull();
});

it('says why a certificate stays when its removal is refused', function () {
    $certificate = Certificate::create([
        'application_id' => $this->site->id, 'type' => CertificateType::LetsEncrypt,
        'status' => CertificateStatus::Failed, 'domains' => ['example.test'],
    ]);
    ($this->refuse)(new ProvisioningFailedException('verify_serving', 'slow-reference', 'container_not_answering'));

    $this->actingAs(User::factory()->admin()->create())
        ->deleteJson("/api/applications/{$this->site->id}/certificate")
        ->assertStatus(500)
        ->assertJsonPath('message', __('application.failure_reason.container_not_answering'))
        ->assertJsonPath('reference', 'slow-reference');

    expect($certificate->fresh()->status)->toBe(CertificateStatus::Failed);
});

it('answers within the time of one request when a slow app refuses the removal of a certificate', function () {
    // The certificate never worked, so the app was told https and the panel's own address is http.
    $certificate = Certificate::create([
        'application_id' => $this->site->id, 'type' => CertificateType::LetsEncrypt,
        'status' => CertificateStatus::Failed, 'domains' => ['example.test'],
    ]);
    expect($this->site->compose)->toContain('https://example.test')
        ->and($this->site->fresh()->url())->toBe('http://example.test');

    config(['server.docker.readiness.timeout' => 150, 'server.docker.readiness.interval' => 3]);
    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);
    Bus::fake([CheckContainer::class]);
    $start = now();
    $disk = (string) $this->site->compose;
    Process::fake(function ($process) use (&$disk) {
        $args = (array) $process->command;
        $line = implode(' ', $args);
        if (in_array('tee', $args, true) && str_ends_with($line, '/compose.yml')) {
            $disk = (string) $process->input;
        }

        return match (true) {
            in_array('cat', $args, true) && str_ends_with($line, '/compose.yml') => Process::result(output: $disk),
            in_array('curl', $args, true) => Process::result(output: '000'),
            in_array('config', $args, true) => Process::result(output: (string) json_encode(['name' => 'sv-app-1', 'services' => ['server' => [
                'image' => 'gitea/gitea:28', 'ports' => [['mode' => 'ingress', 'host_ip' => '127.0.0.1', 'target' => 3000, 'published' => (string) $this->site->app_port, 'protocol' => 'tcp']],
            ]]])),
            in_array('inspect', $args, true) => Process::result(output: '0 '.now()->subHour()->toIso8601ZuluString()),
            in_array('json', $args, true) => Process::result(output: (string) json_encode(['Name' => 'sv-app-1-server-1', 'State' => 'running'])),
            in_array('ps', $args, true) => Process::result(output: "abc123\n"),
            default => Process::result(),
        };
    });

    expect(fn () => app(RemoveCertificate::class)->execute($certificate->load('application')))
        ->toThrow(fn (ProvisioningFailedException $e) => expect($e->reason)->toBe('container_not_answering'));

    expect((int) $start->diffInSeconds(now()))->toBeGreaterThan(150)->toBeLessThanOrEqual(ContainerSupervisor::CHANGE_AND_BACK)
        ->and($disk)->toContain('https://example.test')
        ->and($this->site->fresh()->compose)->toBe($disk);
});
