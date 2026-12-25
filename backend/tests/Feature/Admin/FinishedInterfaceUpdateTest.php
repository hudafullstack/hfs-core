<?php

use App\Enums\PanelUpdateStatus;
use App\Models\PanelUpdate;
use App\Services\Panel\PanelLayout;
use App\Services\Panel\PanelPhpBinary;
use App\Services\Panel\PanelReleases;
use App\Services\Panel\ReleaseUpdateScript;
use App\Services\Panel\UpdateScript;
use Illuminate\Support\Facades\File;

/*
 * A release brings its interface ready-made (frontend/scripts/finished-interface.mjs), and an update
 * installs it instead of building one. The step is cut out of the rendered script and run under bash,
 * with a node and an npm that write down what they are asked.
 */

beforeEach(function () {
    $this->scratch = sys_get_temp_dir().'/update-interface-'.bin2hex(random_bytes(4));
    $this->asked = $this->scratch.'/asked';
    $bin = $this->scratch.'/bin';
    File::ensureDirectoryExists($bin);
    // `node …/finished-interface.mjs install` puts an interface in place, unless $FINISHED says there is none.
    file_put_contents($bin.'/node', '#!/bin/bash
echo "node $*" >>'.$this->asked.'
[ "${FINISHED:-0}" = 0 ] || exit "$FINISHED"
[[ "$*" == *" install"* ]] || exit 0
next="$(dirname "$(dirname "$1")")/.next"; mkdir -p "$next/standalone"; echo -n finished >"$next/standalone/server.js"
');
    file_put_contents($bin.'/npm', '#!/bin/bash
echo "npm $*" >>'.$this->asked.'
[[ "$*" == *"run build"* ]] || { mkdir -p "$2/node_modules/next"; exit 0; }
mkdir -p "$2/.next/standalone"; echo -n built >"$2/.next/standalone/server.js"
');
    chmod($bin.'/node', 0755);
    chmod($bin.'/npm', 0755);
    config(['panel_update.node_bin_dir' => $bin]);
});

afterEach(fn () => File::deleteDirectory($this->scratch));

/** The rendered script of the in-place flow, with the panel's folder moved to the scratch directory. */
function inPlaceUpdate(bool $dryRun = false): string
{
    $update = PanelUpdate::create(['status' => PanelUpdateStatus::Pending, 'from_commit' => str_repeat('a', 40), 'to_version' => '99.0.0']);

    return str_replace(dirname(base_path()).'/frontend', test()->scratch.'/frontend', app(UpdateScript::class)->render($update, '99.0.0', $dryRun));
}

function releasedUpdate(): string
{
    $layout = new PanelLayout(test()->scratch.'/panel/current/backend');

    return (new ReleaseUpdateScript($layout, new PanelReleases($layout), new PanelPhpBinary))
        ->render(new PanelUpdate(['id' => 1, 'from_commit' => str_repeat('a', 40)]), '99.0.0');
}

/** Run the lines from `note $step` to the next step, as the update does. */
function interfaceStep(string $script, string $step = 'frontend_build', string $env = ''): string
{
    expect(preg_match('/^\h*note '.$step.'\n(.*?)^\h*note /ms', $script, $piece))->toBe(1);
    $bash = 'set -uo pipefail; NEXT_MOVED=0; STEP='.$step.'; '.$env."\ntrap 'echo \"FAILED \$STEP\"; exit 1' ERR\nset -e\n"
        .str_replace('sudo -u '.config('panel_update.app_user').' -H ', '', $piece[1])
        ."\necho \"DONE moved=\$NEXT_MOVED\"";
    exec('bash -c '.escapeshellarg($bash).' 2>&1', $out);

    return implode("\n", $out);
}

function asked(): array
{
    return is_file(test()->asked) ? explode("\n", trim(file_get_contents(test()->asked))) : [];
}

describe('an update in place', function () {
    beforeEach(function () {
        $this->frontend = $this->scratch.'/frontend';
        File::ensureDirectoryExists($this->frontend.'/.next/standalone');
        file_put_contents($this->frontend.'/.next/standalone/server.js', 'old');
        File::ensureDirectoryExists($this->frontend.'/node_modules/next');
    });

    it('installs the finished interface and builds nothing', function () {
        $out = interfaceStep(inPlaceUpdate());

        expect($out)->toContain('DONE moved=1')
            ->and(asked())->toBe(["node {$this->frontend}/scripts/finished-interface.mjs install --minutes=2"])
            ->and(file_get_contents($this->frontend.'/.next/standalone/server.js'))->toBe('finished')
            // What the last build needed is of no use any more.
            ->and(is_dir($this->frontend.'/node_modules'))->toBeFalse()
            // Kept until the new one has answered: a failed health check goes back to it.
            ->and(file_get_contents($this->frontend.'/.next.panel-previous/standalone/server.js'))->toBe('old');
    });

    it('builds it when there is no finished one', function () {
        $out = interfaceStep(inPlaceUpdate(), env: 'export FINISHED=1');

        expect($out)->toContain('DONE moved=1')
            ->and(asked())->toBe([
                "node {$this->frontend}/scripts/finished-interface.mjs install --minutes=2",
                "npm --prefix {$this->frontend} ci --no-audit --no-fund",
                "npm --prefix {$this->frontend} run build:source",
            ])
            ->and(file_get_contents($this->frontend.'/.next/standalone/server.js'))->toBe('built')
            ->and(file_get_contents($this->frontend.'/.next.panel-previous/standalone/server.js'))->toBe('old')
            ->and(is_dir($this->frontend.'/node_modules/next'))->toBeTrue();
    });

    it('fails in that step when the packages for a build cannot be installed', function () {
        file_put_contents($this->scratch.'/bin/npm', "#!/bin/sh\nexit 1\n");

        expect(interfaceStep(inPlaceUpdate(), env: 'export FINISHED=1'))->toBe('FAILED frontend_build');
    });

    it('downloads it while the panel is still up, and carries on when that fails', function () {
        $script = inPlaceUpdate();
        $fetch = "node {$this->frontend}/scripts/finished-interface.mjs fetch --rev=v99.0.0 || true";

        expect(substr_count($script, $fetch))->toBe(1)
            // After the release itself, which says which interface is its own.
            ->and(strpos($script, $fetch))->toBeGreaterThan(strpos($script, 'merge-base --is-ancestor'))
            ->and(strpos($script, $fetch))->toBeLessThan(strpos($script, 'note maintenance_on'));
    });

    it('goes back when the new interface does not answer', function (array $server, string $result, ?string $asks = null) {
        // It was not built here, so nothing has shown yet that it runs on this server.
        $server += ['listens' => '127.0.0.1:3100', 'code' => '204', 'active' => 0, 'restarts' => 0];
        $script = inPlaceUpdate();
        preg_match('/^\h*INTERFACE_OK=0\n.*?^\h*test "\$INTERFACE_OK" = "1"$/ms', $script, $piece);
        $listening = $server['listens'] === null ? '' : 'LISTEN 0 511 '.$server['listens'].' 0.0.0.0:* users:(("node",pid=4242,fd=20))';
        foreach ([
            'systemctl' => 'case "$*" in *MainPID*) echo 4242 ;; *NRestarts*) echo '.$server['restarts'].' ;; is-active*) exit '.$server['active'].' ;; *) exit 9 ;; esac',
            'ss' => "echo 'LISTEN 0 511 127.0.0.1:18080 0.0.0.0:* users:((\"other\",pid=42,fd=3))'\necho '{$listening}'",
            'curl' => "echo \"\$*\" >>{$this->asked}\nprintf {$server['code']}\n[ {$server['code']} != 000 ]",
            'sleep' => '',
        ] as $name => $body) {
            file_put_contents($this->scratch.'/bin/'.$name, "#!/bin/sh\n{$body}\n");
            chmod($this->scratch.'/bin/'.$name, 0755);
        }
        exec('bash -c '.escapeshellarg("PATH={$this->scratch}/bin:\$PATH\ntrap 'echo FAILED; exit 1' ERR\nset -euo pipefail\n{$piece[0]}\necho PASSED").' 2>&1', $out);

        expect(implode("\n", $out))->toEndWith($result);
        $asks === null ? expect(asked())->toBe([]) : expect(asked()[0])->toEndWith("http://{$asks}/api/ping");
        // Still in maintenance, and after the version check: a failure restores database and interface.
        expect(strpos($script, $piece[0]))->toBeGreaterThan(strpos($script, 'EXPECTED_VERSION='))
            ->toBeLessThan(strpos($script, 'note maintenance_off'));
    })->with([
        'it answers' => [[], 'PASSED', '127.0.0.1:3100'],
        'a later release has no such route' => [['code' => '404'], 'PASSED', '127.0.0.1:3100'],
        'the server gave it another port and every address' => [['listens' => '*:4000'], 'PASSED', '127.0.0.1:4000'],
        'the server gave it an address of its own' => [['listens' => '[fd00::5]:3100'], 'PASSED', '[fd00::5]:3100'],
        'it is broken' => [['code' => '500'], 'FAILED', '127.0.0.1:3100'],
        'it hangs' => [['code' => '000'], 'FAILED', '127.0.0.1:3100'],
        'it ends right after the start, again and again' => [['listens' => null, 'restarts' => 4], 'FAILED'],
        'it is down' => [['listens' => null, 'active' => 3], 'FAILED'],
        'it runs, but we cannot see where' => [['listens' => null], "the interface was not checked.\nPASSED"],
    ]);

    it('changes nothing on a dry run', function () {
        $out = interfaceStep(inPlaceUpdate(dryRun: true));

        expect($out)->toContain("node {$this->frontend}/scripts/finished-interface.mjs install")
            ->and($out)->toContain('DONE')
            ->and(asked())->toBe([])
            ->and(file_get_contents($this->frontend.'/.next/standalone/server.js'))->toBe('old')
            ->and(is_dir($this->frontend.'/node_modules/next'))->toBeTrue();
    });
});

it('installs the finished interface into a release directory, from the shared repository', function () {
    $script = releasedUpdate();
    expect(preg_match('#mkdir -p \'([^\']+/releases/[^\']+)\'#', $script, $m))->toBe(1);
    $release = $m[1];

    expect(interfaceStep($script))->toContain('DONE')
        ->and(asked())->toBe(["node {$release}/frontend/scripts/finished-interface.mjs install --repo={$this->scratch}/panel/shared/repo --rev=v99.0.0"])
        ->and(file_get_contents($release.'/frontend/.next/standalone/server.js'))->toBe('finished');
});

it('builds it in the release directory when there is no finished one', function () {
    expect(interfaceStep(releasedUpdate(), env: 'export FINISHED=1'))->toContain('DONE')
        ->and(asked()[1])->toEndWith('/frontend ci --no-audit --no-fund')
        ->and(asked()[2])->toEndWith('/frontend run build:source')
        ->and(asked())->toHaveCount(3);
});
