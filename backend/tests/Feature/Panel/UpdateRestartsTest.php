<?php

use App\Models\PanelUpdate;
use App\Services\Panel\PanelLayout;
use App\Services\Panel\PanelPhpBinary;
use App\Services\Panel\PanelReleases;
use App\Services\Panel\ReleaseUpdateScript;
use App\Services\Panel\UpdateRestarts;
use App\Services\Panel\UpdateScript;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/*
 * Ubuntu's updates restarted PHP-FPM and the web server after every package (panel-fpm 20 times in
 * five minutes on a fresh server, each a moment of 502s). needrestart now leaves them alone and one
 * refresh runs when apt is done: PHP-FPM is reloaded gently, a web server restarted once.
 */

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/update-restarts-'.uniqid();
    foreach (['/usr/local/sbin', '/etc/systemd/system', '/etc/apt/apt.conf.d', '/etc/needrestart/conf.d', '/etc/php/8.4/fpm', '/run'] as $dir) {
        File::ensureDirectoryExists($this->root.$dir);
    }
    config(['panel_update.update_restarts_root' => $this->root, 'panel_update.slug' => 'panel', 'panel_update.php_version' => '8.4']);
});

afterEach(fn () => File::deleteDirectory($this->root));

/** Installer functions under bash, as InstallerOverlapTest runs them. */
function restartsInstallerRun(string $body, string ...$functions): array
{
    $script = 'set -Eeuo pipefail
        '.installerFunctions(...$functions).'
        ok() { echo "ok: $*"; }; warn() { echo "warn: $*"; }
        '.$body;

    exec('bash -c '.escapeshellarg($script).' 2>&1', $out, $code);

    return ['code' => $code, 'out' => implode("\n", $out)];
}

/** Run bash with fake commands on PATH; returns [exit code, output]. */
function runWithFakes(string $script, array $fakes, array $env = []): array
{
    $bin = sys_get_temp_dir().'/update-restarts-bin-'.uniqid();
    File::ensureDirectoryExists($bin);
    foreach ($fakes as $name => $body) {
        File::put("{$bin}/{$name}", "#!/bin/bash\n{$body}\n");
        chmod("{$bin}/{$name}", 0755);
    }

    $envLine = implode(' ', array_map(fn ($k, $v) => $k.'='.escapeshellarg($v), array_keys($env), $env));
    exec('env -i PATH='.escapeshellarg($bin.':/usr/bin:/bin').' '.$envLine.' bash -c '.escapeshellarg($script).' 2>&1', $out, $code);
    File::deleteDirectory($bin);

    return [$code, implode("\n", $out)];
}

it('writes exactly the files the installer writes', function () {
    $dir = $this->root.'/installer';
    File::ensureDirectoryExists($dir.'/conf.d');
    foreach (['/usr/local/sbin', '/etc/systemd/system', '/etc/apt/apt.conf.d'] as $sub) {
        File::ensureDirectoryExists($dir.$sub);
    }

    $run = restartsInstallerRun('PANEL_SLUG=panel
        keep_web_from_needrestart '.escapeshellarg($dir.'/conf.d').'
        install_apply_updates '.escapeshellarg($dir), 'keep_web_from_needrestart', 'install_apply_updates');

    expect($run['code'])->toBe(0, $run['out'])
        ->and(file_get_contents($dir.'/conf.d/panel-web.conf'))->toBe(UpdateRestarts::needrestartConf('panel'))
        ->and(file_get_contents($dir.'/usr/local/sbin/panel-apply-updates'))->toBe(UpdateRestarts::script('panel'))
        ->and(file_get_contents($dir.'/etc/systemd/system/panel-apply-updates.service'))->toBe(UpdateRestarts::unit('panel'))
        ->and(file_get_contents($dir.'/etc/systemd/system/panel-apply-updates.timer'))->toBe(UpdateRestarts::timer('panel'))
        ->and(file_get_contents($dir.'/etc/apt/apt.conf.d/99panel-apply-updates'))->toBe(UpdateRestarts::aptHook('panel'))
        ->and(fileperms($dir.'/usr/local/sbin/panel-apply-updates') & 0777)->toBe(0755);
});

it('writes no needrestart exception on a server without needrestart', function () {
    $run = restartsInstallerRun('PANEL_SLUG=panel; keep_web_from_needrestart /nonexistent; echo "RC=$?"', 'keep_web_from_needrestart');

    expect($run['out'])->toBe('RC=0');
});

it('installs it with the services, and gives the panel master a reload grace', function () {
    // The first update run on a new server read apt's hooks before this one existed.
    expect(installerFn('install_services'))->toContain('run systemctl start --no-block "${PANEL_SLUG}-apply-updates.service"');
    expect(installerFn('install_services'))->toContain('keep_web_from_needrestart')
        ->and(installerFn('install_services'))->toContain('install_apply_updates')
        ->and(installerFn('write_panel_fpm_master'))->toContain("[global]\nprocess_control_timeout = 30s\n");
});

it('makes needrestart skip what the refresh handles and its own helper, and nothing else', function () {
    $file = $this->root.'/nr.conf';
    File::put($file, UpdateRestarts::needrestartConf('panel'));

    // needrestart reads its conf.d with Perl `do`, then matches each unit against every key.
    $perl = 'our %nrconf; do $ARGV[0]; die $@ if $@; '
        .'for my $u (@ARGV[1..$#ARGV]) { my $skip = grep { $u =~ /$_/ && !$nrconf{override_rc}{$_} } keys %{$nrconf{override_rc}}; print "$u=", ($skip ? "skip" : "restart"), "\n" }';
    exec('perl -e '.escapeshellarg($perl).' '.escapeshellarg($file).' panel-fpm.service php8.4-fpm.service php8.3-fpm.service nginx.service apache2.service lshttpd.service panel-apply-updates.service mysql.service mariadb.service mongod.service postgresql@16-main.service redis-server.service ssh.service mysqld_exporter.service panel-fpmx.service otherpanel-fpm.service otherpanel-apply-updates.service 2>&1', $out, $code);

    expect($code)->toBe(0, implode("\n", $out))
        ->and($out)->toBe([
            'panel-fpm.service=skip', 'php8.4-fpm.service=skip', 'php8.3-fpm.service=skip',
            'nginx.service=skip', 'apache2.service=skip', 'lshttpd.service=skip', 'panel-apply-updates.service=skip',
            'mysql.service=skip', 'mariadb.service=skip', 'mongod.service=skip', 'postgresql@16-main.service=skip', 'redis-server.service=skip',
            'ssh.service=restart', 'mysqld_exporter.service=restart', 'panel-fpmx.service=restart', 'otherpanel-fpm.service=restart',
            'otherpanel-apply-updates.service=restart',
        ]);
});

it('reloads PHP-FPM, restarts a web server once, and leaves other services alone', function () {
    [$code, $out] = runWithFakes(str_replace('/run/panel-', test()->root.'/run/panel-', UpdateRestarts::script('panel')), [
        'sleep' => 'exit 0',
        'pgrep' => 'exit 1',
        'needrestart' => 'printf "NEEDRESTART-VER: 3.6\nNEEDRESTART-SVC: panel-fpm.service\nNEEDRESTART-SVC: php8.4-fpm.service\nNEEDRESTART-SVC: nginx.service\nNEEDRESTART-SVC: ssh.service\n"',
        'systemctl' => 'echo "systemctl $*" >&2',
    ]);

    expect($code)->toBe(0)
        ->and($out)->toContain('systemctl reload panel-fpm.service')
        ->and($out)->toContain('systemctl reload php8.4-fpm.service')
        ->and($out)->toContain('systemctl restart nginx.service')
        ->and($out)->not->toContain('restart panel-fpm.service')
        ->and($out)->not->toContain('ssh.service');
});

it('restarts PHP-FPM when the gentle reload fails, so the fix still lands', function () {
    [, $out] = runWithFakes(str_replace('/run/panel-', test()->root.'/run/panel-', UpdateRestarts::script('panel')), [
        'sleep' => 'exit 0',
        'pgrep' => 'exit 1',
        'needrestart' => 'echo "NEEDRESTART-SVC: php8.4-fpm.service"',
        'systemctl' => 'echo "systemctl $*" >&2; [ "$1" = reload ] && exit 1; exit 0',
    ]);

    expect($out)->toContain('systemctl restart php8.4-fpm.service')
        ->and($out)->toContain("could not reload php8.4-fpm.service\n")->toContain('restarted php8.4-fpm.service');
});

it('waits while apt is still busy', function () {
    // Busy for the first two checks, then quiet: three more checks before it acts.
    [, $out] = runWithFakes(str_replace('/run/panel-', test()->root.'/run/panel-', UpdateRestarts::script('panel')), [
        'sleep' => 'echo slept >&2',
        'pgrep' => '[ "$1" = -x ] || exit 1; n=$(cat /tmp/ur-pgrep-$PPID 2>/dev/null || echo 0); n=$((n+1)); echo $n > /tmp/ur-pgrep-$PPID; [ "$n" -le 2 ] && exit 0; exit 1',
        'needrestart' => 'echo "NEEDRESTART-SVC: panel-fpm.service"',
        'systemctl' => 'echo "systemctl $*" >&2',
    ]);
    exec('rm -f /tmp/ur-pgrep-*');

    expect(substr_count($out, 'slept'))->toBeGreaterThanOrEqual(4)
        ->and($out)->toContain('systemctl reload panel-fpm.service');
});

/**
 * The script on a server with services on an old library. The queue unit, the lock and the file apt's
 * hook leaves are real files below `$root`; `$pid` is what the running worker wrote into the lock.
 *
 * @return array{int, string}
 */
function databaseRefresh(array $fakes = [], string $needrestartConf = '', ?string $pid = '4242', ?string $retry = ''): array
{
    $root = test()->root;
    $backend = $root.'/backend';
    File::ensureDirectoryExists($backend.'/storage/framework');
    File::put($root.'/needrestart.conf', $needrestartConf);
    if ($retry !== null) {
        File::put($root.'/pending', $retry);
    }
    File::delete($backend.'/storage/framework/queue-worker.lock');
    if ($pid !== null) {
        File::put($backend.'/storage/framework/queue-worker.lock', $pid."\nRunBackup\n");
    }

    return runWithFakes(str_replace('pending=/run/panel-apply-updates.pending', 'export SCRIPT_PID=$$; pending='.$root.'/pending', UpdateRestarts::script('panel')), [
        'sleep' => 'exit 0',
        'pgrep' => 'exit 1',
        'needrestart' => 'printf "NEEDRESTART-SVC: %s\n" redis-server.service nginx.service postgresql@16-main.service mariadb.service cron.service',
        ...$fakes,
        'systemctl' => 'case "$*" in
            "show -p MainPID --value panel-queue.service") echo 4242; exit ;;
            "show -p ExecStart --value panel-queue.service") echo "{ path=/usr/bin/php8.4 ; argv[]=/usr/bin/php8.4 '.$backend.'/artisan queue:work --queue=high,default ; ignore_errors=no ; pid=0 }"; exit ;;
            "is-failed "*) [ -e '.$root.'/down ]; exit ;; esac
            echo "systemctl $*" >&2
            '.($fakes['systemctl'] ?? ''),
    ], ['NEEDRESTART_CONF' => $root.'/needrestart.conf', 'ROOT' => $root, 'LOCK' => $backend.'/storage/framework/queue-worker.lock']);
}

/** The units restarted, in order. */
function restartedUnits(string $out): array
{
    preg_match_all('/^restarted (\S+)$/m', $out, $m);

    return $m[1];
}

it('restarts the databases, then Redis, and keeps the worker from starting a job meanwhile', function () {
    // The worker's own way to take the lock, tried during every restart.
    [$code, $out] = databaseRefresh(['systemctl' => 'flock -n -s "$LOCK" true && echo "a job could start" >&2; exit 0']);

    expect($code)->toBe(0, $out)
        ->and(restartedUnits($out))->toBe(['nginx.service', 'mariadb.service', 'postgresql@16-main.service', 'redis-server.service'])
        // Once, for nginx: a web server does not wait for the worker.
        ->and(substr_count($out, 'a job could start'))->toBe(1)
        ->and(file_exists($this->root.'/pending'))->toBeFalse();
    exec('flock -n -s '.escapeshellarg($this->root.'/backend/storage/framework/queue-worker.lock').' true', $o, $free);
    expect($free)->toBe(0);
});

it('waits for the job the worker has', function () {
    // The lock is not free for two tries, then it is.
    [$code, $out] = databaseRefresh(['flock' => 'n=$(cat "$ROOT/tries" 2>/dev/null || echo 0); echo $((n+1)) > "$ROOT/tries"; [ "$n" -lt 2 ] && exit 1; exec /usr/bin/flock "$@"']);

    expect($code)->toBe(0, $out)
        ->and(substr_count($out, 'waiting to restart mariadb.service postgresql@16-main.service redis-server.service: RunBackup is running'))->toBe(1)
        ->and(strpos($out, 'RunBackup is running'))->toBeLessThan(strpos($out, 'restarted mariadb'));
});

it('never restarts a database by force, and says that it is still owed', function (array $fakes, ?string $pid, string $reason) {
    [$code, $out] = databaseRefresh($fakes, pid: $pid);

    expect($code)->toBe(1)
        ->and(restartedUnits($out))->toBe(['nginx.service'])
        ->and($out)->toContain("not restarted yet: mariadb.service postgresql@16-main.service redis-server.service ({$reason}); looking again in a few minutes")
        ->and(file_exists($this->root.'/pending'))->toBeTrue();
})->with([
    'a job that takes hours' => [['flock' => 'exit 1'], '4242', 'RunBackup is running'],
    'a worker of an older release, which takes no lock' => [[], null, 'the queue worker does not say whether it has a job'],
    'a lock file from an earlier worker' => [[], '17', 'the queue worker does not say whether it has a job'],
    'an update of the panel' => [['pgrep' => '[ "$*" = "-f -- -update/update-[0-9]+\.sh" ]'], '4242', 'an update of the panel is running'],
]);

it('does not take a scan that failed for nothing to do', function (int $failing) {
    [$code, $out] = databaseRefresh(['needrestart' => 'n=$(cat "$ROOT/scans" 2>/dev/null || echo 1); echo $((n+1)) > "$ROOT/scans"
        [ "$n" = '.$failing.' ] && { echo "cannot read /proc" >&2; exit 2; }; echo "NEEDRESTART-SVC: mysql.service"']);

    expect($code)->toBe(1)
        ->and($out)->toContain('needrestart failed, looking again in a few minutes: cannot read /proc')
        ->and(restartedUnits($out))->toBe([])
        ->and(file_exists($this->root.'/pending'))->toBeTrue();
})->with([1, 2]);

it('tries a restart that failed again, also when the service is down and no longer listed', function () {
    [$code, $out] = databaseRefresh([
        'needrestart' => 'echo "NEEDRESTART-SVC: mysql.service"', 'systemctl' => 'exit 1',
    ]);
    expect($code)->toBe(1)
        ->and($out)->toContain('could not restart mysql.service')
        ->and(file_get_contents($this->root.'/pending'))->toContain('mysql.service');

    $retry = file_get_contents($this->root.'/pending');
    [$code, $out] = databaseRefresh(['needrestart' => 'exit 0'], retry: $retry);
    // Running again by now: nothing to do.
    expect($code)->toBe(0, $out)->and(restartedUnits($out))->toBe([]);

    touch($this->root.'/down');
    [$code, $out] = databaseRefresh(['needrestart' => 'exit 0'], retry: $retry);
    expect($code)->toBe(0, $out)->and(restartedUnits($out))->toBe(['mysql.service'])
        ->and(file_exists($this->root.'/pending'))->toBeFalse();
});

it('starts a Redis that is down although the worker cannot run without it', function () {
    touch($this->root.'/down');
    // No worker: it needs Redis. Nothing is listed: a service that is down runs on no library.
    [$code, $out] = databaseRefresh(['needrestart' => 'exit 0', 'flock' => 'echo asked for the lock; exit 1', 'systemctl' => 'rm -f "$ROOT/down"'], pid: null, retry: 'redis-server.service');

    expect($code)->toBe(0, $out)
        ->and(restartedUnits($out))->toBe(['redis-server.service'])
        ->and($out)->not->toContain('asked for the lock')
        ->and(file_exists($this->root.'/pending'))->toBeFalse()
        ->and(file_exists($this->root.'/pending.working'))->toBeFalse();
});

it('leaves PHP-FPM and the web server alone while a request of the panel works on a database', function (bool $ends) {
    // A reload cuts the request off, its lock goes with it, and the database would be next.
    File::ensureDirectoryExists($this->root.'/backend/storage/framework');
    touch($requests = $this->root.'/backend/storage/framework/panel-requests.lock');
    [$code, $out] = databaseRefresh(['flock' => 'if [ "$*" = "-w 10 -x 8" ]; then n=$(cat "$ROOT/tries" 2>/dev/null || echo 0); echo $((n+1)) > "$ROOT/tries"; [ "$n" -lt '.($ends ? 2 : 9999).' ] && exit 1; fi; exec /usr/bin/flock "$@"']);

    expect(substr_count($out, 'waiting to refresh PHP-FPM and the web server: a task of the panel is running'))->toBe(1);
    if ($ends) {
        expect($code)->toBe(0, $out)->and(restartedUnits($out))->toBe(['nginx.service', 'mariadb.service', 'postgresql@16-main.service', 'redis-server.service']);
    } else {
        expect($code)->toBe(1)->and(restartedUnits($out))->toBe([])->and(file_exists($this->root.'/pending'))->toBeTrue();
    }
    exec('flock -n -x '.escapeshellarg($requests).' true', $o, $free);
    expect($free)->toBe(0);
})->with(['it ends' => [true], 'it does not' => [false]]);

it('is not forgotten when it is killed', function () {
    // SIGKILL runs no trap. The parent of the fake is the script.
    [$code] = databaseRefresh(['needrestart' => 'kill -9 "$SCRIPT_PID"; sleep 1'], retry: 'mysql.service');

    expect($code)->not->toBe(0)
        ->and(file_get_contents($this->root.'/pending.working'))->toContain('mysql.service')
        // The timer starts the unit for either file.
        ->and(UpdateRestarts::unit('panel'))->toContain("ConditionPathExists=|/run/panel-apply-updates.pending\nConditionPathExists=|/run/panel-apply-updates.working\n");

    touch($this->root.'/down');
    File::delete($this->root.'/pending');
    [$code, $out] = databaseRefresh(['needrestart' => 'exit 0', 'systemctl' => 'rm -f "$ROOT/down"'], retry: null);

    expect($code)->toBe(0, $out)
        ->and(restartedUnits($out))->toBe(['mysql.service'])
        ->and(glob($this->root.'/pending*'))->toBe([]);
});

it('switches the timer on again when only that is missing', function () {
    Process::fake();
    $this->artisan('panel:update-restarts')->assertSuccessful();

    Process::fake(fn ($process) => Process::result(exitCode: in_array('is-active', $process->command, true) ? 3 : 0));
    $this->artisan('panel:update-restarts')->expectsOutputToContain('Enabled panel-apply-updates.timer')->assertSuccessful();

    Process::assertRan(fn ($process) => $process->command === ['systemctl', 'enable', '--now', 'panel-apply-updates.timer']);
});

it('looks again when apt ran while it was restarting', function () {
    [$code, $out] = databaseRefresh([
        'needrestart' => '[ -e "$ROOT/second" ] && u=postgresql@18-main || u=mysql; [ -e "$ROOT/all" ] || echo "NEEDRESTART-SVC: $u.service"',
        'systemctl' => 'case "$*" in *mysql*) touch "$ROOT/second" "$ROOT/pending" ;; *postgres*) touch "$ROOT/all" ;; esac; exit 0',
    ]);

    expect($code)->toBe(0, $out)->and(restartedUnits($out))->toBe(['mysql.service', 'postgresql@18-main.service']);
});

it('keeps the needrestart settings the owner has made', function (string $own, array $left) {
    $panel = UpdateRestarts::needrestartConf('panel');
    $all = ['mariadb.service', 'postgresql@16-main.service', 'redis-server.service'];

    // Their file read before the panel's, and after it.
    foreach ([$own."\n".$panel, $panel."\n".$own] as $conf) {
        [$code, $out] = databaseRefresh([], $conf);
        expect($code)->toBe(0, $out)->and(array_values(array_diff($all, restartedUnits($out))))->toBe($left);
    }
})->with([
    'none' => ['', []],
    'one excluded' => ['$nrconf{override_rc}{qr(^mariadb)} = 0;', ['mariadb.service']],
    'only listing' => ['$nrconf{restart} = "l";', ['mariadb.service', 'postgresql@16-main.service', 'redis-server.service']],
    'nothing by default, one allowed' => ['$nrconf{defno} = 1; $nrconf{override_rc}{qr(^redis)} = 1;', ['mariadb.service', 'postgresql@16-main.service']],
    'one always allowed' => ['$nrconf{override_rc}{qr(^mariadb)} = 1;', []],
]);

it('leaves only the unit alone that the owner has a rule for', function () {
    $file = $this->root.'/nr.conf';
    File::put($file, '$nrconf{override_rc}{qr(^postgresql\@16-main)} = 1; $nrconf{override_rc}{qr(maria)} = 1;'."\n".UpdateRestarts::needrestartConf('panel'));
    $perl = 'our %nrconf; do $ARGV[0]; die $@ if $@; for my $u (@ARGV[1..$#ARGV]) { print "$u=", join(",", map { $nrconf{override_rc}{$_} eq "" ? "panel" : "own" } grep { $u =~ /$_/ } keys %{$nrconf{override_rc}}), "\n" }';
    exec('perl -e '.escapeshellarg($perl).' '.escapeshellarg($file).' postgresql@14-main.service postgresql@16-main.service postgresql@18-main.service mariadb.service mysql.service 2>&1', $out);

    expect($out)->toBe(['postgresql@14-main.service=panel', 'postgresql@16-main.service=own', 'postgresql@18-main.service=panel', 'mariadb.service=own', 'mysql.service=panel']);
});

it('writes no exception for needrestart when the refresh could not be set up', function (string $broken) {
    $exception = $this->root.'/etc/needrestart/conf.d/panel-web.conf';
    Process::fake(fn ($process) => Process::result(exitCode: $broken !== '' && in_array($broken, $process->command, true) ? 1 : 0));
    if ($broken === '') {
        File::deleteDirectory($this->root.'/usr/local/sbin');
        File::put($exception, 'left from before');
    }

    $this->artisan('panel:update-restarts')->assertFailed();

    expect(file_exists($exception))->toBeFalse();
})->with(['no script' => [''], 'systemd not reloaded' => ['daemon-reload'], 'no timer' => ['enable']]);

it('starts the refresh after apt, except during the installer\'s own apt runs', function () {
    // Read back by apt itself: its config strings cannot escape a double quote.
    $hook = $this->root.'/hook';
    File::put($hook, UpdateRestarts::aptHook('panel'));
    exec('apt-config -c '.escapeshellarg($hook).' dump DPkg::Post-Invoke 2>&1', $dump, $code);
    $line = collect($dump)->first(fn (string $l) => str_contains($l, 'apply-updates'));
    expect($code)->toBe(0)->and($line)->not->toBeNull();
    preg_match('/^DPkg::Post-Invoke:: "(.*)";$/', $line, $m);
    $command = $m[1];
    expect($command)->toBe('if [ -z ${NEEDRESTART_SUSPEND:+x} ] && [ -d /run/systemd/system ]; then touch /run/panel-apply-updates.pending; systemctl start --no-block panel-apply-updates.service >/dev/null 2>&1 || true; fi');
    $command = str_replace('/run/panel-', $this->root.'/run/panel-', $command);
    // The hook silences systemctl, so the fake writes down what it was asked.
    $log = $this->root.'/systemctl.log';
    $fakes = ['systemctl' => 'echo "systemctl $*" >> '.escapeshellarg($log)];

    runWithFakes($command, $fakes, ['NEEDRESTART_SUSPEND' => '1']);
    expect(file_exists($log))->toBeFalse()->and(file_exists($this->root.'/run/panel-apply-updates.pending'))->toBeFalse();

    runWithFakes($command, $fakes);
    expect(is_dir('/run/systemd/system'))->toBeTrue()
        ->and(file_get_contents($log))->toBe("systemctl start --no-block panel-apply-updates.service\n")
        ->and(file_exists($this->root.'/run/panel-apply-updates.pending'))->toBeTrue();
});

it('writes the files on an older server, then has nothing left to do', function () {
    $master = $this->root.'/etc/php/8.4/fpm/php-fpm-panel.conf';
    File::put($master, "[global]\npid = /run/php/php8.4-fpm-panel.pid\ninclude = /etc/panel/fpm/*.conf\n");
    Process::fake();

    $this->artisan('panel:update-restarts')->assertSuccessful();

    expect(file_get_contents($this->root.'/etc/needrestart/conf.d/panel-web.conf'))->toBe(UpdateRestarts::needrestartConf('panel'))
        ->and(file_get_contents($this->root.'/usr/local/sbin/panel-apply-updates'))->toBe(UpdateRestarts::script('panel'))
        ->and(fileperms($this->root.'/usr/local/sbin/panel-apply-updates') & 0777)->toBe(0755)
        ->and(file_get_contents($this->root.'/etc/systemd/system/panel-apply-updates.service'))->toBe(UpdateRestarts::unit('panel'))
        ->and(file_get_contents($this->root.'/etc/apt/apt.conf.d/99panel-apply-updates'))->toBe(UpdateRestarts::aptHook('panel'))
        ->and(file_get_contents($master))->toBe("[global]\nprocess_control_timeout = 30s\npid = /run/php/php8.4-fpm-panel.pid\ninclude = /etc/panel/fpm/*.conf\n");
    Process::assertRan(fn ($p) => $p->command === ['systemctl', 'daemon-reload']);
    // An apt run already going never loaded the new hook: the refresh is started once right away.
    Process::assertRan(fn ($p) => $p->command === ['systemctl', 'start', '--no-block', 'panel-apply-updates.service']);

    $this->artisan('panel:update-restarts')
        ->expectsOutputToContain('already refreshed once')
        ->assertSuccessful();
    // Still the one daemon-reload and refresh from the first run.
    Process::assertRanTimes(fn ($p) => $p->command === ['systemctl', 'daemon-reload'], 1);
    Process::assertRanTimes(fn ($p) => ($p->command[1] ?? null) === 'start', 1);
});

it('leaves a master that already has a grace as it is', function () {
    expect(UpdateRestarts::masterWithGrace("[global]\nprocess_control_timeout = 10s\n"))->toBeNull()
        ->and(UpdateRestarts::masterWithGrace("pid = x\n"))->toBeNull();
});

it('skips the needrestart exception where needrestart is not installed', function () {
    File::deleteDirectory($this->root.'/etc/needrestart');
    Process::fake();

    $this->artisan('panel:update-restarts')->assertSuccessful();

    expect(file_exists($this->root.'/etc/needrestart/conf.d/panel-web.conf'))->toBeFalse()
        ->and(file_exists($this->root.'/usr/local/sbin/panel-apply-updates'))->toBeTrue();
});

it('changes nothing on a dry run', function () {
    Process::fake();

    $this->artisan('panel:update-restarts', ['--dry-run' => true])
        ->expectsOutputToContain('Would write')
        ->assertSuccessful();

    expect(file_exists($this->root.'/usr/local/sbin/panel-apply-updates'))->toBeFalse();
    Process::assertNothingRan();
});

it('reaches existing servers through both updaters, without failing the update', function () {
    $script = app(UpdateScript::class)->render(new PanelUpdate(['id' => 1, 'from_commit' => str_repeat('a', 40)]), '1.0.17');
    $layout = new PanelLayout('/var/www/panel/current/backend');
    $release = (new ReleaseUpdateScript($layout, new PanelReleases($layout), new PanelPhpBinary))
        ->render(new PanelUpdate(['id' => 1, 'from_commit' => str_repeat('a', 40)]), '1.0.2');

    foreach ([$script, $release] as $rendered) {
        $line = collect(explode("\n", $rendered))->first(fn (string $l) => str_contains($l, 'panel:update-restarts'));
        expect($line)->toContain('|| echo "WARNING');
    }
    expect($script)->toContain('note configure_update_restarts')
        // Before the restart, which applies the panel master's grace.
        ->and(strpos($script, 'note configure_update_restarts'))->toBeLessThan(strpos($script, 'note restart_services'));
});
