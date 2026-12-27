<?php

use App\Services\Panel\WorkerLock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Sleep;

/*
 * The queue worker and the script that restarts databases take turns through one file lock. Laravel's
 * real worker loop here, and `flock` as the script uses it, from a process of its own.
 */
beforeEach(function () {
    mkdir($dir = sys_get_temp_dir().'/worker-lock-'.uniqid());
    config(['panel_update.worker_lock' => $dir.'/queue-worker.lock', 'queue.default' => 'database', 'cache.default' => 'array']);
    $GLOBALS['seen'] = [];
});

afterEach(fn () => File::deleteDirectory(dirname(WorkerLock::path())));

/** Could the script refresh PHP-FPM and the web server now? */
function scriptCouldRefreshTheWeb(): bool
{
    exec('flock -n -x '.escapeshellarg(WorkerLock::requestsPath()).' true', $out, $code);

    return $code === 0;
}

/** Could the script restart a database now? With what the file says. */
function scriptCouldRestart(): array
{
    exec('flock -n -x '.escapeshellarg(WorkerLock::path()).' true', $out, $code);

    return [$code === 0, explode("\n", trim((string) file_get_contents(WorkerLock::path())))];
}

class WorkerLockProbe implements ShouldQueue
{
    use Queueable;

    public function __construct(public bool $nested = false, public bool $fails = false) {}

    public function handle(): void
    {
        if ($this->nested) {
            WorkerLockProbe::dispatchSync();
        }

        $GLOBALS['seen'][] = scriptCouldRestart();
        // A job does not run in PHP-FPM: that need not wait.
        $GLOBALS['web'] = scriptCouldRefreshTheWeb();

        throw_if($this->fails, new RuntimeException('broken job'));
    }
}

function runWorker(): void
{
    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0]);
}

it('holds the lock while it has a job, says which, and gives it back', function (array $job) {
    WorkerLockProbe::dispatch(...$job);
    runWorker();

    expect($GLOBALS['seen'])->not->toBeEmpty()->and($GLOBALS['web'])->toBeTrue();
    foreach ($GLOBALS['seen'] as [$free, $says]) {
        expect($free)->toBeFalse()->and($says)->toBe([(string) getmypid(), 'WorkerLockProbe']);
    }
    // Idle: the script may restart, and knows that this worker takes locks.
    expect(scriptCouldRestart())->toBe([true, [(string) getmypid()]]);
})->with(['a job' => [[]], 'a job that runs another one directly' => [[true]], 'a job that fails' => [[false, true]]]);

it('starts no job while the script has the lock', function () {
    touch(WorkerLock::path());
    $script = proc_open(['flock', '-x', WorkerLock::path(), 'sh', '-c', 'echo has it; read done'], [['pipe', 'r'], ['pipe', 'w']], $pipes);
    fgets($pipes[1]);
    $loop = fn () => app('events')->until(new Looping('database', 'default', new WorkerOptions));

    expect($loop())->toBeFalse();

    fwrite($pipes[0], "\n");
    proc_close($script);

    expect($loop())->not->toBeFalse();
});

it('never stops the queue over a lock it cannot use', function () {
    config(['panel_update.worker_lock' => '/nonexistent/lock']);
    WorkerLockProbe::dispatch();
    config(['panel_update.worker_lock' => '/nonexistent/lock']);

    expect(app('events')->until(new Looping('database', 'default', new WorkerOptions)))->not->toBeFalse();
});

it('uses a new file when somebody removed the old one', function () {
    $loop = fn () => app('events')->until(new Looping('database', 'default', new WorkerOptions));
    $lock = app(WorkerLock::class);
    expect($lock->take())->toBeTrue();
    unlink(WorkerLock::path());
    $loop();

    expect(file_exists(WorkerLock::path()))->toBeTrue()->and(scriptCouldRestart()[0])->toBeFalse();
});

it('keeps the script out while a request works on a database, and leaves the worker\'s name alone', function () {
    file_put_contents(WorkerLock::path(), "4242\n");
    $during = null;

    expect(WorkerLock::during(function () use (&$during) {
        $during = [scriptCouldRestart(), scriptCouldRefreshTheWeb()];
    }))->toBeTrue()
        ->and($during)->toBe([[false, ['4242']], false])
        ->and([scriptCouldRestart(), scriptCouldRefreshTheWeb()])->toBe([[true, ['4242']], true]);

    expect(fn () => WorkerLock::during(fn () => throw new RuntimeException('import failed')))->toThrow(RuntimeException::class);
    expect(scriptCouldRestart()[0])->toBeTrue();
});

it('waits for a restart that is going on, and does nothing when it does not end', function () {
    Sleep::fake();
    touch(WorkerLock::path());
    $script = proc_open(['flock', '-x', WorkerLock::path(), 'sh', '-c', 'echo has it; read done'], [['pipe', 'r'], ['pipe', 'w']], $pipes);
    fgets($pipes[1]);
    $ran = false;

    expect(WorkerLock::during(function () use (&$ran) {
        $ran = true;
    }, wait: 3))->toBeFalse()->and($ran)->toBeFalse();
    Sleep::assertSleptTimes(3);

    fwrite($pipes[0], "\n");
    proc_close($script);
});
