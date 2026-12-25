<?php

use App\Services\Panel\SystemctlRetry;

/*
 * An update that had only the restart of its services left went back: in that second Ubuntu's automatic
 * updates had replaced systemd ("Message recipient disconnected from message bus without replying").
 */

/** @return array{code: int, out: string, calls: int} */
function askSystemctl(string $answers, string $after = 'echo CONTINUED'): array
{
    $calls = tempnam(sys_get_temp_dir(), 'systemctl-');
    $script = 'set -uo pipefail
        '.SystemctlRetry::GUARD.'
        sudo() { echo "$*" >>'.escapeshellarg($calls).'; N=$(wc -l <'.escapeshellarg($calls).'); '.$answers.' }
        sleep() { echo "slept $1"; }
        trap "echo WENT BACK; exit 1" ERR
        set -e
        ask_systemctl restart panel-fpm.service
        '.$after;
    exec('bash -c '.escapeshellarg($script).' 2>&1', $out, $code);
    $asked = file($calls, FILE_IGNORE_NEW_LINES) ?: [];
    unlink($calls);

    expect(array_unique($asked))->toBe(['systemctl restart panel-fpm.service']);

    return ['code' => $code, 'out' => implode("\n", $out), 'calls' => count($asked)];
}

it('asks again until systemd answers', function (string $answer) {
    $run = askSystemctl('(( N > 2 )) || { echo '.escapeshellarg($answer).' >&2; return 1; }');

    expect($run['out'])->toContain('CONTINUED', $answer, 'slept 5')
        ->and($run['out'])->not->toContain('WENT BACK')
        ->and($run['calls'])->toBe(3);
})->with([
    'Failed to restart panel-fpm.service: Message recipient disconnected from message bus without replying',
    'Failed to connect to bus: No such file or directory',
    // Ubuntu 26.04.
    'Failed to connect to system scope bus via local transport: Connection refused',
    'Failed to restart panel-fpm.service: Transport endpoint is not connected',
    'Failed to restart panel-fpm.service: Connection reset by peer',
    'Warning! D-Bus connection terminated.',
]);

it('starts a service that really fails only once, and the update goes back', function () {
    $run = askSystemctl('echo "Job for panel-fpm.service failed because the control process exited with error code." >&2; return 1;');

    expect($run['out'])->toContain('Job for panel-fpm.service failed', 'WENT BACK')->not->toContain('CONTINUED', 'slept')
        ->and($run['calls'])->toBe(1);
});

it('gives up in the end', function () {
    $run = askSystemctl('echo "Failed to connect to bus: Connection refused" >&2; return 1;');

    expect($run['out'])->toContain('WENT BACK')->and($run['calls'])->toBe(SystemctlRetry::TRIES);
});

it('asks again for the same answers as install.sh', function () {
    $answers = function (string $code): array {
        preg_match_all('/\*"([a-z -]+)"\*/', $code, $found);

        return $found[1];
    };

    expect($answers(SystemctlRetry::GUARD))->toBe($answers(installerFn('systemd_was_busy')))->toHaveCount(6)
        ->and(installerSource())->toContain('SYSTEMD_BUSY_TRIES="${SYSTEMD_BUSY_TRIES:-'.SystemctlRetry::TRIES.'}"');
});
