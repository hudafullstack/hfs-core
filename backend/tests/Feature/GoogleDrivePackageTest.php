<?php

use Google\Client;
use Google\Service\Drive;
use Illuminate\Support\Facades\File;

/*
 * google/apiclient-services holds the classes of every Google API: a 50 MB download, which took an
 * installation 15 to 20 minutes on a slow line to GitHub. The panel uses one API, so the Drive part comes with its
 * code (packages/google-apiclient-services).
 */

it('takes the Google classes from its own code instead of downloading them', function () {
    $lock = json_decode(File::get(base_path('composer.lock')), true);
    $package = collect($lock['packages'])->firstWhere('name', 'google/apiclient-services');
    $own = json_decode(File::get(base_path('packages/google-apiclient-services/composer.json')), true);

    expect($package['dist']['type'])->toBe('path')
        ->and($package['dist']['url'])->toBe('packages/google-apiclient-services')
        ->and($package)->not->toHaveKey('source')
        // Servers that have the panel take new files only with a new version.
        ->and($package['version'])->toBe($own['version']);
});

it('reaches existing servers when its files change', function () {
    $root = base_path('packages/google-apiclient-services');
    $sum = hash('sha256', collect(File::allFiles($root.'/src'))
        ->map(fn ($file) => 'src/'.$file->getRelativePathname())
        ->push('autoload.php')->sort()->values()
        ->map(fn (string $file) => $file.' '.hash_file('sha256', $root.'/'.$file))
        ->implode("\n"));

    $own = json_decode(File::get($root.'/composer.json'), true);
    $lock = json_decode(File::get(base_path('composer.lock')), true);
    $package = collect($lock['packages'])->firstWhere('name', 'google/apiclient-services');

    // Composer installs the package again only when its composer.json has changed.
    expect($own['extra']['files-sha256'])->toBe($sum, "The files changed. Write {$sum} into packages/google-apiclient-services/composer.json.")
        ->and($package['extra']['files-sha256'] ?? null)->toBe($sum, 'Run: composer update google/apiclient-services')
        ->and(File::get($root.'/README.md'))->toContain('v'.$own['version'])
        ->and(File::get(base_path('../NOTICE')))->toContain('google/apiclient-services v'.$own['version'].',');
});

it('has every Google class the panel and its packages use', function () {
    $used = collect([app_path(), base_path('vendor/masbug/flysystem-google-drive-ext/src'), base_path('vendor/google/apiclient/src'), base_path('packages/google-apiclient-services/src')])
        ->flatMap(fn (string $folder) => File::allFiles($folder))
        ->flatMap(function ($file) {
            preg_match_all('/^use (Google\\\\[A-Za-z0-9_\\\\]+)/m', $file->getContents(), $found);

            return $found[1];
        })
        ->unique()
        ->values();

    expect($used)->toContain(Drive::class, Drive\DriveFile::class, Drive\FileList::class, Drive\Permission::class);

    foreach ($used as $class) {
        expect(class_exists($class) || interface_exists($class))->toBeTrue("{$class} is missing");
    }
});

it('can load every class of the Drive part', function () {
    $source = base_path('packages/google-apiclient-services/src');

    $classes = collect(File::allFiles($source))
        ->map(fn ($file) => 'Google\\Service\\'.strtr(substr($file->getRelativePathname(), 0, -4), '/', '\\'));

    expect($classes->count())->toBeGreaterThan(80)
        ->and($classes->reject(fn (string $class) => class_exists($class))->all())->toBe([])
        ->and(new Drive(new Client))->files->toBeInstanceOf(Drive\Resource\Files::class);
});
