<?php

use App\Exceptions\Server\Application\ProvisioningFailedException;
use App\Services\Server\Applications\ContainerSupervisor;
use App\Services\Server\Applications\Installers\DockerAppInstaller;

require_once __DIR__.'/../../Support/Recipes/RecipeApiTestSupport.php';

beforeEach(fn () => recipeApiSetup());
afterEach(fn () => recipeApiCleanup());

it('publishes a disabled recipes changed URL before exposing its real vhost on enable', function () {
    $site = recipeInstall(recipeSite('gitea', ['docker_secrets' => []]));
    $site->forceFill(['status' => 'active', 'disabled_at' => now()])->save();
    app(DockerAppInstaller::class)->syncUrl($site, 'https://changed.test');
    $containers = Mockery::mock(ContainerSupervisor::class)->makePartial();
    $containers->shouldReceive('apply')->once()->withArgs(function ($application, $root) {
        return str_contains($application->compose, 'GITEA__server__ROOT_URL: "https://changed.test"')
            && $root === '/home/owner/site/public_html' && $application->disabled_at !== null;
    });
    app()->instance(ContainerSupervisor::class, $containers);

    $this->actingAs(recipeApiViewer('application', manage: true))
        ->postJson('/api/applications/'.$site->id.'/enable')->assertOk()
        ->assertJsonPath('application.is_disabled', false);

    expect($site->fresh()->disabled_at)->toBeNull();
});

it('keeps a recipe disabled when its stored compose cannot be applied on enable', function () {
    $site = recipeInstall(recipeSite('gitea', ['docker_secrets' => []]));
    $site->forceFill(['status' => 'active', 'disabled_at' => now()])->save();
    $containers = Mockery::mock(ContainerSupervisor::class)->makePartial();
    $containers->shouldReceive('apply')->once()->andThrow(new ProvisioningFailedException('compose_write', 'enable-reference'));
    app()->instance(ContainerSupervisor::class, $containers);

    $this->actingAs(recipeApiViewer('application', manage: true))
        ->postJson('/api/applications/'.$site->id.'/enable')->assertStatus(500);

    expect($site->fresh()->disabled_at)->not->toBeNull();
});

it('does not publish containers when a viewer is forbidden to enable the recipe', function () {
    $site = recipeInstall(recipeSite('gitea', ['docker_secrets' => []]));
    $site->forceFill(['status' => 'active', 'disabled_at' => now()])->save();
    $containers = Mockery::mock(ContainerSupervisor::class)->makePartial();
    $containers->shouldNotReceive('apply');
    app()->instance(ContainerSupervisor::class, $containers);

    $this->actingAs(recipeApiViewer('application'))
        ->postJson('/api/applications/'.$site->id.'/enable')->assertForbidden();

    expect($site->fresh()->disabled_at)->not->toBeNull();
});

describe('a refused resume says why (F3)', function () {
    function refuseRecipeEnable(ProvisioningFailedException $why): void
    {
        $containers = Mockery::mock(ContainerSupervisor::class)->makePartial();
        $containers->shouldReceive('apply')->once()->andThrow($why);
        app()->instance(ContainerSupervisor::class, $containers);
    }

    it('names the reason the container step gave, keeping code, reference and status', function () {
        $site = recipeInstall(recipeSite('gitea', ['docker_secrets' => []]));
        $site->forceFill(['status' => 'active', 'disabled_at' => now()])->save();
        refuseRecipeEnable(new ProvisioningFailedException('container_restarting', 'loop-reference', 'container_restarting'));

        $this->actingAs(recipeApiViewer('application', manage: true))
            ->postJson('/api/applications/'.$site->id.'/enable')
            ->assertStatus(500)
            ->assertJsonPath('code', 'server_operation_failed')
            ->assertJsonPath('reference', 'loop-reference')
            ->assertJsonPath('reason', 'container_restarting')
            ->assertJsonPath('message', __('errors/application.availability_failed_because', [
                'reason' => __('application.failure_reason.container_restarting'),
            ]));

        expect($site->fresh()->disabled_at)->not->toBeNull();
    });

    it('answers in the language the user asked for', function () {
        $site = recipeInstall(recipeSite('gitea', ['docker_secrets' => []]));
        $site->forceFill(['status' => 'active', 'disabled_at' => now()])->save();
        refuseRecipeEnable(new ProvisioningFailedException('container_restarting', 'loop-reference', 'container_restarting'));

        $message = $this->actingAs(recipeApiViewer('application', manage: true))
            ->withHeader('Accept-Language', 'de')
            ->postJson('/api/applications/'.$site->id.'/enable')
            ->assertStatus(500)
            ->json('message');

        expect($message)->toStartWith('Die Anwendung konnte nicht wieder eingeschaltet werden.')
            ->toContain(__('application.failure_reason.container_restarting', [], 'de'));
    });

    it('keeps the old message when the step gave no reason', function () {
        $site = recipeInstall(recipeSite('gitea', ['docker_secrets' => []]));
        $site->forceFill(['status' => 'active', 'disabled_at' => now()])->save();
        refuseRecipeEnable(new ProvisioningFailedException('compose_write', 'write-reference'));

        $this->actingAs(recipeApiViewer('application', manage: true))
            ->postJson('/api/applications/'.$site->id.'/enable')
            ->assertStatus(500)
            ->assertJsonPath('message', __('errors/application.availability_failed'))
            ->assertJsonMissingPath('reason');
    });

    it('shows what the compose check found in the file', function () {
        // `compose_invalid` carries sentences, not a code. After an update with stricter rules they are
        // all the owner has to go by: the site was paused, and does not come back until the file is changed.
        $site = recipeInstall(recipeSite('gitea', ['docker_secrets' => []]));
        $site->forceFill(['status' => 'active', 'disabled_at' => now()])->save();
        refuseRecipeEnable(new ProvisioningFailedException('compose_invalid', '', 'Service app sets kernel parameters.'));

        $this->actingAs(recipeApiViewer('application', manage: true))
            ->postJson('/api/applications/'.$site->id.'/enable')
            ->assertStatus(500)
            ->assertJsonPath('message', 'The application could not be turned back on. Service app sets kernel parameters.');
    });

    it('never shows a code without a sentence', function () {
        $site = recipeInstall(recipeSite('gitea', ['docker_secrets' => []]));
        $site->forceFill(['status' => 'active', 'disabled_at' => now()])->save();
        refuseRecipeEnable(new ProvisioningFailedException('container_start', '', 'not_a_known_code'));

        $this->actingAs(recipeApiViewer('application', manage: true))
            ->postJson('/api/applications/'.$site->id.'/enable')
            ->assertStatus(500)
            ->assertJsonPath('message', __('errors/application.availability_failed'))
            ->assertJsonMissingPath('reason');
    });
});
