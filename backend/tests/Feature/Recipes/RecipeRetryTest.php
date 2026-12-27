<?php

use App\Models\Application;
use App\Models\SystemUser;
use App\Models\User;
use App\Services\Recipes\RecipeRegistry;
use App\Services\Server\Applications\SetupReset;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../../Support/Recipes/RecipeTestSupport.php';

/*
 * "Retry setup" of a one-click container site. Its data is in volumes and in files its owner edits, so
 * nothing is deleted, and a newer recipe never moves a site that runs to other versions.
 */
beforeEach(function () {
    recipeSetup();
    $this->seed(PermissionSeeder::class);

    // The recipes the panel ships. The site's container: running, stopped, none, or Docker does not answer.
    $this->shipped = function (string $container): void {
        config(['recipes.path' => resource_path('recipes')]);
        app(RecipeRegistry::class)->flush();
        Process::fake(function ($process) use ($container) {
            $args = (array) $process->command;

            return match (true) {
                ! in_array('ps', $args, true) => Process::result(),
                $container === 'unknown' => Process::result(exitCode: 1, errorOutput: 'Cannot connect to the Docker daemon at unix:///var/run/docker.sock.'),
                $container === 'running', $container === 'stopped' && in_array('--all', $args, true) => Process::result(output: "3f1c\n"),
                default => Process::result(),
            };
        });
    };
    $this->image = fn (Application $site): string => preg_match('/^\s*image: (gitea\S+)/m', (string) $site->compose, $found) === 1 ? $found[1] : '';
    $this->fromOlderRecipe = function (): Application {
        $site = recipeInstall(recipeSite('gitea', ['docker_secrets' => []]));
        $site->forceFill(['compose' => preg_replace('/gitea\/gitea:\S+/', 'gitea/gitea:1', $site->compose), 'status' => 'failed'])->save();

        return $site;
    };
});

it('deletes nothing, and says so', function () {
    $site = recipeSite('demo_multi', ['status' => 'failed', 'unfinished_setup' => [], 'steps' => ['ensure_account', 'create_directory', 'start_app']]);
    $ran = new ArrayObject;
    Process::fake(function ($process) use ($ran) {
        $ran[] = implode(' ', (array) $process->command);

        return Process::result();
    });

    expect(app(SetupReset::class)->deletes($site))->toBeNull();
    app(SetupReset::class)->run($site);
    expect(array_filter($ran->getArrayCopy(), fn ($line) => str_contains($line, '-delete')))->toBe([]);
});

it('does not mark a new container site as one to start from nothing', function () {
    Queue::fake();
    $owner = SystemUser::create(['username' => 'owner', 'home_path' => '/home/owner']);
    $this->actingAs(User::factory()->admin()->create())->postJson('/api/applications', [
        'name' => 'new', 'domain' => 'new.example.com', 'system_user_id' => $owner->id, 'site_type' => 'demo_multi', 'admin_email' => 'owner@example.com',
    ])->assertCreated();

    expect(Application::query()->sole()->unfinished_setup)->toBeNull();
});

it('keeps the versions of a site although the recipe has newer ones, its container being :dataset', function (string $container) {
    ($this->shipped)($container);

    expect(($this->image)(recipeInstall(($this->fromOlderRecipe)())))->toBe('gitea/gitea:1');
})->with(['running', 'stopped', 'unknown']);

it('takes the newer recipe when the setup never made a container', function () {
    ($this->shipped)('none');

    expect(($this->image)(recipeInstall(($this->fromOlderRecipe)())))->not->toBe('gitea/gitea:1')->toStartWith('gitea/gitea:');
});

it('applies what the owner corrected before the retry, also while a container is up', function () {
    ($this->shipped)('running');
    $site = recipeInstall(recipeSite('openobserve', ['docker_secrets' => null, 'settings' => ['admin_email' => 'typo@example']]));
    $site->forceFill(['status' => 'failed', 'settings' => ['admin_email' => 'owner@example.test']])->save();

    expect($site->compose)->toContain('typo@example')
        ->and(recipeInstall($site)->compose)->toContain('owner@example.test')->not->toContain('typo@example');
});
