<?php

use App\Models\Application;
use App\Models\ServerCapability;
use App\Models\SystemUser;
use App\Services\Recipes\Exceptions\InvalidRecipeException;
use App\Services\Recipes\RecipeRegistry;
use App\Services\Recipes\RecipeSchema;
use App\Services\Server\WebServers\ApacheDriver;
use App\Services\Server\WebServers\NginxDriver;
use Illuminate\Support\Facades\Process;

/*
 * nginx ends a connection after 1,000 requests. A page of Twenty loads 1,300 files over one HTTP/2
 * connection and stayed blank: 3 of 11 visits good on Ubuntu 22.04, 5 of 11 on 24.04 and 26.04, and
 * every one with the higher limit.
 */

beforeEach(function () {
    config(['recipes.path' => resource_path('recipes')]);
    app(RecipeRegistry::class)->flush();
    ServerCapability::create(['stack' => 'docker', 'web_server' => 'nginx', 'capabilities' => ['serving_profiles' => ['docker']], 'source' => 'installer', 'verified_at' => now()]);
    $owner = SystemUser::create(['username' => 'siteowner', 'home_path' => '/home/siteowner']);

    $this->render = function (string $type, string $version, string $driver = NginxDriver::class) use ($owner): string {
        Process::fake(fn ($process) => in_array('nginx', (array) $process->command, true)
            ? Process::result(errorOutput: $version === '' ? 'what?' : "nginx version: nginx/{$version} (Ubuntu)")
            : Process::result());

        return app($driver)->renderConfig(Application::forceCreate([
            'system_user_id' => $owner->id, 'name' => 'App', 'slug' => 'app', 'domain' => 'app.example.com', 'site_type' => $type,
            'serving_profile' => 'docker', 'app_port' => 20001, 'container_port' => 3000, 'image' => 'nginx:alpine', 'status' => 'active', 'web_root' => '/',
        ])->load('systemUser'), '/home/siteowner/app/public_html');
    };
});

it('lets one connection carry all files of such a page, by the name this nginx knows', function (string $version, string $line, string $other) {
    expect(($this->render)('twenty', $version))->toContain("\n    {$line}\n")->not->toContain($other);
})->with([
    'Ubuntu 22.04' => ['1.18.0', 'http2_max_requests 100000;', 'keepalive_requests'],
    'the last with the old name' => ['1.19.6', 'http2_max_requests 100000;', 'keepalive_requests'],
    'the first with the new one' => ['1.19.7', 'keepalive_requests 100000;', 'http2_max_requests'],
    'Ubuntu 24.04' => ['1.24.0', 'keepalive_requests 100000;', 'http2_max_requests'],
    'Ubuntu 26.04' => ['1.28.0', 'keepalive_requests 100000;', 'http2_max_requests'],
]);

it('keeps nginx\'s own limit for every other site, which slows down an attack', function (string $type, string $version) {
    expect(($this->render)($type, $version))->not->toContain('keepalive_requests')->not->toContain('http2_max_requests');
})->with([
    'another one-click app' => ['gitea', '1.18.0'],
    'an image of one\'s own' => ['docker', '1.24.0'],
    'when the version is not known' => ['twenty', ''],
]);

it('leaves Apache alone, which has no such limit', function () {
    expect(($this->render)('twenty', '1.24.0', ApacheDriver::class))->not->toContain('requests 100000');
});

it('is only asked for by an app that was seen to need it', function () {
    $asking = array_filter(
        glob(resource_path('recipes/*/recipe.json')),
        fn (string $file): bool => json_decode(file_get_contents($file), true)['many_files'] ?? false,
    );

    expect(array_map(fn (string $file): string => basename(dirname($file)), array_values($asking)))->toBe(['twenty']);
});

it('takes nothing but true or false', function () {
    $recipe = json_decode(file_get_contents(resource_path('recipes/twenty/recipe.json')), true);

    expect(fn () => RecipeSchema::check(['many_files' => 'yes'] + $recipe, resource_path('recipes/twenty')))->toThrow(InvalidRecipeException::class);
});
