<?php

/*
 * install.sh takes the interface a release brings ready-made (frontend/scripts/finished-interface.mjs)
 * and builds one only when there is none for the code it installs.
 */

/**
 * $call with a fake sudo (drops `-u panel -H`), and a node and an npm that write down what they are
 * asked. $node is node's exit code; null leaves the script out, as in releases up to v8.0.3.
 */
function interfaceInstall(string $call, ?int $node = 0): array
{
    $dir = sys_get_temp_dir().'/installer-interface-'.bin2hex(random_bytes(4));
    foreach (['bin', 'node', 'app/frontend/scripts', 'app/frontend/node_modules/next'] as $d) {
        mkdir($dir.'/'.$d, 0777, true);
    }
    if ($node !== null) {
        file_put_contents($dir.'/app/frontend/scripts/finished-interface.mjs', '');
    }
    $scripts = $node === null ? ['build' => 'next build'] : ['build' => 'node scripts/build.mjs', 'build:source' => 'next build'];
    file_put_contents($dir.'/app/frontend/package.json', json_encode(['scripts' => $scripts], JSON_PRETTY_PRINT));
    file_put_contents($dir.'/bin/sudo', "#!/bin/sh\necho \"as \$2\" >>{$dir}/asked\nshift 3\nexec \"\$@\"\n");
    file_put_contents($dir.'/node/node', "#!/bin/sh\necho \"node \$*\" >>{$dir}/asked\necho 'from the script'\nexit ".($node ?? 0)."\n");
    file_put_contents($dir.'/node/npm', "#!/bin/sh\necho \"npm \$*\" >>{$dir}/asked\n");
    foreach (['bin/sudo', 'node/node', 'node/npm'] as $f) {
        chmod($dir.'/'.$f, 0755);
    }

    $script = 'set -Eeuo pipefail
        '.installerFunctions('finished_interface', 'frontend_download', 'build_frontend', 'build_was_killed').'
        say() { printf "%s\n" "$*"; }; ok() { echo "ok: $*"; }; step() { echo "step: $*"; }; die() { echo "DIE: $*"; exit 1; }
        run() { "$@"; }; chown() { :; }; progress_start() { echo "progress: $1"; }; progress_stop() { :; }
        frontend_deps() { echo "PACKAGES"; }; package_manager_busy() { return 1; }; req_oom_kills() { echo 0; }
        PATH='.escapeshellarg($dir.'/bin').':$PATH; APP_DIR='.escapeshellarg($dir.'/app').'; APP_USER=panel
        NODE_BIN='.escapeshellarg($dir.'/node/node').'; LOG_FILE='.escapeshellarg($dir.'/log').'; : >"$LOG_FILE"
        SCHEME=https; API_HOST=api.example.test; PANEL_HOST=panel.example.test
        '.$call;
    exec('bash -c '.escapeshellarg($script).' 2>&1', $out, $code);

    $run = [
        'code' => $code,
        'out' => implode("\n", $out),
        'asked' => str_replace($dir, '', (string) @file_get_contents($dir.'/asked')),
        'log' => (string) file_get_contents($dir.'/log'),
        'settings' => (string) @file_get_contents($dir.'/app/frontend/.env.production'),
        'packages' => is_dir($dir.'/app/frontend/node_modules'),
    ];
    exec('rm -rf '.escapeshellarg($dir));

    return $run;
}

it('installs the finished interface as the panel account and builds nothing', function () {
    $run = interfaceInstall('build_frontend');

    expect($run['code'])->toBe(0, $run['out'])
        ->and($run['asked'])->toBe("as panel\nnode /app/frontend/scripts/finished-interface.mjs install\n")
        ->and($run['out'])->toContain('ok: the interface of this release')
        ->and($run['out'])->not->toContain('PACKAGES')
        ->and($run['log'])->toContain('from the script')
        // Left by an installation that still built it here.
        ->and($run['packages'])->toBeFalse()
        // Written first: the interface reads its addresses when it starts.
        ->and($run['settings'])->toBe("NEXT_PUBLIC_API_URL=https://api.example.test\nNEXT_PUBLIC_APP_URL=https://panel.example.test\n");
});

it('says why it builds, and builds', function (?int $node, string $build) {
    $run = interfaceInstall('build_frontend', $node);

    expect($run['code'])->toBe(0, $run['out'])
        ->and($run['out'])->toContain('This code has no ready-made interface, or it could not be downloaded, so this server builds it')
        ->and($run['out'])->toContain('PACKAGES')
        // Straight from the source: `build` would try the download once more.
        ->and($run['asked'])->toContain("npm --prefix /app/frontend run {$build}\n")
        ->and($run['out'])->toContain('ok: panel built');
})->with([
    'there is none for this code' => [1, 'build:source'],
    'the code is older than finished interfaces' => [null, 'build'],
]);

it('downloads the finished interface while it waits, and the packages only without one', function () {
    $finished = interfaceInstall('frontend_download');
    $none = interfaceInstall('frontend_download', 1);

    expect($finished['asked'])->toContain('finished-interface.mjs fetch')
        ->and($finished['out'])->not->toContain('PACKAGES')
        ->and($none['out'])->toContain('PACKAGES');
});
