<?php

use App\Models\Application;
use App\Models\SystemUser;
use App\Services\Server\Applications\ApplicationPrivateDirectory;
use App\Services\Server\Php\RuntimeOwnership;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->user = SystemUser::create([
        'username' => 'siteowner',
        'home_path' => '/home/siteowner',
        'shell' => '/bin/bash',
        'sudo' => false,
    ]);

    $this->site = Application::forceCreate([
        'system_user_id' => $this->user->id,
        'name' => 'Custom PHP',
        'slug' => 'custom-php',
        'domain' => 'custom-php.test',
        'site_type' => 'php',
        'serving_profile' => 'php',
        'php_version' => '8.4',
        'status' => 'active',
        'web_root' => '/',
    ]);

    $this->root = '/home/siteowner/custom-php';
    $this->private = $this->root.'/private';
    $this->fs = (object) ['locked' => true, 'exists' => false, 'ran' => []];
});

function fakePrivateDirectoryFs(): void
{
    Process::fake(function ($process) {
        $cmd = $process->command[0] === 'sudo' ? array_slice($process->command, 2) : $process->command;
        test()->fs->ran[] = $cmd;

        if ($cmd[0] === 'stat' && end($cmd) === test()->private) {
            return test()->fs->exists
                ? Process::result(output: 'directory')
                : Process::result(exitCode: 1);
        }

        if ($cmd[0] === 'stat' && end($cmd) === test()->root) {
            return Process::result(output: 'directory|root|4242');
        }

        if ($cmd[0] === 'mkdir' && end($cmd) === test()->private) {
            if (test()->fs->locked) {
                return Process::result(errorOutput: 'Operation not permitted', exitCode: 1);
            }
            test()->fs->exists = true;

            return Process::result();
        }

        if ($cmd[0] === 'chattr') {
            test()->fs->locked = $cmd[1] === '+i';

            return Process::result();
        }

        if ($cmd[0] === 'lsattr') {
            return Process::result(output: (test()->fs->locked ? '----i---------e-------' : '--------------e-------').' '.$cmd[2]);
        }

        return Process::result();
    });
}

function privateDirCommands(): array
{
    return array_map(fn (array $cmd): string => implode(' ', $cmd), test()->fs->ran);
}

it('creates private folder owned by the site user with mode 0700 when isolated and re-locks the root', function () {
    fakePrivateDirectoryFs();

    $ownership = Mockery::mock(RuntimeOwnership::class);
    $ownership->shouldReceive('runsAsOwnUser')->andReturn(true);
    $ownership->shouldReceive('secretFileGroup')->andReturn('siteowner');
    app()->instance(RuntimeOwnership::class, $ownership);

    expect(app(ApplicationPrivateDirectory::class)->ensure($this->site))->toBeTrue()
        ->and($this->fs->locked)->toBeTrue()
        ->and(privateDirCommands())->toContain("chown -h siteowner:siteowner {$this->private}")
        ->and(privateDirCommands())->toContain("chmod 0700 {$this->private}");
});

it('uses web server group and mode 0770 on a shared PHP-FPM pool', function () {
    fakePrivateDirectoryFs();

    $ownership = Mockery::mock(RuntimeOwnership::class);
    $ownership->shouldReceive('runsAsOwnUser')->andReturn(false);
    $ownership->shouldReceive('secretFileGroup')->andReturn('www-data');
    app()->instance(RuntimeOwnership::class, $ownership);

    expect(app(ApplicationPrivateDirectory::class)->ensure($this->site))->toBeTrue()
        ->and($this->fs->locked)->toBeTrue()
        ->and(privateDirCommands())->toContain("chown -h siteowner:www-data {$this->private}")
        ->and(privateDirCommands())->toContain("chmod 0770 {$this->private}");
});

it('leaves an existing private folder untouched', function () {
    $this->fs->exists = true;
    fakePrivateDirectoryFs();

    expect(app(ApplicationPrivateDirectory::class)->ensure($this->site))->toBeFalse()
        ->and(privateDirCommands())->toBe(["stat -c %F {$this->private}"]);
});

it('skips non-PHP applications', function (string $profile) {
    $this->site->forceFill(['serving_profile' => $profile])->save();
    fakePrivateDirectoryFs();

    expect(app(ApplicationPrivateDirectory::class)->ensure($this->site))->toBeFalse()
        ->and($this->fs->ran)->toBe([]);
})->with(['node', 'static', 'docker']);
