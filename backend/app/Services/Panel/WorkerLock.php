<?php

namespace App\Services\Panel;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobPopped;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerIdle;
use Illuminate\Support\Sleep;

/**
 * Lets the root script that restarts the databases and Redis after Ubuntu's updates
 * ({@see UpdateRestarts}) keep out of the queue worker's way, and the worker out of its.
 *
 * The worker holds a shared file lock from before it takes a job until the job is over. The script
 * restarts only while it holds the same lock exclusively, so it never interrupts a job, and no job
 * starts in between: the worker then waits. The kernel gives a lock back when its process ends, so a
 * worker that died leaves nothing behind.
 *
 * The file says who holds it: the worker's process id, and its job while it has one. The script
 * believes a free lock only when that id is the running worker's: a worker of an older release takes
 * no lock, and a free one would say nothing.
 */
class WorkerLock
{
    /** @var resource|null */
    private $file = null;

    private bool $held = false;

    private ?Job $job = null;

    public static function path(): string
    {
        return (string) (config('panel_update.worker_lock') ?: storage_path('framework/queue-worker.lock'));
    }

    public static function requestsPath(): string
    {
        return dirname(self::path()).'/panel-requests.lock';
    }

    public function listen(Dispatcher $events): void
    {
        $events->listen(Looping::class, fn (): ?bool => $this->take() ? null : false);
        $events->listen(JobPopped::class, fn (JobPopped $event) => $this->has($event->job));
        $events->listen(WorkerIdle::class, fn () => $this->release());
        // A job may run another one directly, which raises the same event: only the popped one counts.
        $events->listen(JobAttempted::class, function (JobAttempted $event): void {
            if ($this->job !== null && $event->job === $this->job) {
                $this->release();
                // Behind a long queue the script would never get its turn.
                usleep(50_000);
            }
        });
    }

    /**
     * Keep the script out for work the panel does on a database outside the queue, in a request. Two
     * locks: a second file for PHP-FPM and the web server, whose refresh would cut this request off
     * (an ordinary job does not mind), and the worker's beside its own holder, for the database.
     * Without a word in that file: it says which worker runs.
     *
     * Waits for a restart that is going on. False when it did not end in time; nothing was done.
     */
    public static function during(callable $work, int $wait = 60): bool
    {
        $files = array_filter([@fopen(self::requestsPath(), 'ce'), @fopen(self::path(), 'ce')]);

        try {
            foreach ($files as $file) {
                for (; ! flock($file, LOCK_SH | LOCK_NB); $wait--) {
                    if ($wait <= 0) {
                        return false;
                    }

                    Sleep::for(1)->second();
                }
            }

            $work();

            return true;
        } finally {
            array_map(fclose(...), $files);
        }
    }

    /** False only while the script holds the lock. A lock that cannot be used never stops the queue. */
    public function take(): bool
    {
        if ($this->held || ! $this->open()) {
            return true;
        }

        if (! flock($this->file, LOCK_SH | LOCK_NB, $busy)) {
            return $busy !== 1;
        }

        $this->held = true;
        $this->write();

        return true;
    }

    private function has(?Job $job): void
    {
        if ($job !== null && $this->held) {
            $this->job = $job;
            $this->write(class_basename($job->resolveName()));
        }
    }

    private function release(): void
    {
        $this->job = null;

        if ($this->held) {
            $this->write();
            flock($this->file, LOCK_UN);
            $this->held = false;
        }
    }

    /** Opened once, and again when somebody removed the file: a lock on a removed file is seen by nobody. */
    private function open(): bool
    {
        clearstatcache(true, self::path());

        if ($this->file !== null && (fstat($this->file)['ino'] ?? null) === @fileinode(self::path())) {
            return true;
        }

        // `e`: not handed to the commands a job starts, which may outlive it.
        $this->file = @fopen(self::path(), 'c+e') ?: null;

        return $this->file !== null;
    }

    private function write(string $job = ''): void
    {
        rewind($this->file);
        ftruncate($this->file, 0);
        fwrite($this->file, getmypid()."\n".$job."\n");
        fflush($this->file);
    }
}
