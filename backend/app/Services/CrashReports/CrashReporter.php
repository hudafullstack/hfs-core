<?php

namespace App\Services\CrashReports;

use App\Exceptions\Server\Application\ProvisioningFailedException;
use App\Models\Application;
use App\Models\CrashReport;
use App\Models\PanelUpdate;
use App\Services\Admin\ApiErrorLogWriter;
use App\Services\Applications\SiteTypeManager;
use App\Services\Panel\PanelUpdateOutput;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Throwable;
use WeakMap;

/**
 * Notes the panel's own errors, to be sent by {@see CrashReportSender}.
 *
 * Only while an administrator has said yes, and never in the way: nothing here may turn an error into a
 * second one, and nobody waits for it. The same error is one row with a counter.
 */
class CrashReporter
{
    /** The server's condition, not an error of ours: a full disk, no way to the internet, somebody else's apt. */
    private const CONDITIONS = ['no_space', 'network', 'apt_lock', 'download_unreachable', 'download_timeout', 'download_interrupted'];

    /** @var WeakMap<Throwable, true> a job's error arrives as "failed" and as "reported" */
    private WeakMap $seen;

    /** @var array<string, true> */
    private array $references = [];

    private ?string $job = null;

    private bool $noting = false;

    public function __construct(
        private CrashReports $crashReports,
        private ErrorDescription $errors,
        private AnonymousText $text,
        private FailedCommands $commands,
        private ThisServer $server,
    ) {
        $this->seen = new WeakMap;
    }

    /** Every exception the panel reports passes here: from the API, from a job, from a command of ours. */
    public function reported(Throwable $e, Request $request): void
    {
        $this->quietly(function () use ($e, $request): void {
            if ($request->is('api/*')) {
                // "Busy, try again" is an answer, not an error.
                if (app(ApiErrorLogWriter::class)->status($e, $request) < 500 || ($e->busy ?? false) === true) {
                    return;
                }

                $place = trim($request->method().' '.($request->route()?->uri() ?? ''));

                // What the request carried: a name that was just typed is in no table yet, and one that was
                // just deleted not any more.
                $values = [$request->all(), array_map(fn ($value) => $value instanceof Model ? $value->getAttributes() : $value, $request->route()?->parameters() ?? [])];

                if ($e instanceof FatalError) {
                    // PHP is already on its way out, and what filled the memory is still in it.
                    @ini_set('memory_limit', (string) (memory_get_usage(true) + 64 * 1024 * 1024));
                    $this->error('api', $e, $place, $values);
                } else {
                    $this->afterTheAnswer(fn () => $this->error('api', $e, $place, $values));
                }

                return;
            }

            if ($this->job !== null) {
                $this->error('job', $e, $this->job);
            } elseif (($command = self::command($e)) !== null) {
                $this->error('command', $e, $command);
            }
        });
    }

    public function jobStarted(string $name): void
    {
        $this->job = class_basename($name);
    }

    public function jobEnded(): void
    {
        $this->job = null;
    }

    public function jobFailed(string $name, Throwable $e): void
    {
        $this->quietly(fn () => $this->error('job', $e, class_basename($name)));
    }

    /**
     * A scheduled command runs in a process of its own and reports its exception there. Here only its exit
     * code is seen: 1 can be an ordinary "not all of it worked", above that something stopped it.
     */
    public function scheduledCommandStopped(string $command, int $exitCode): void
    {
        $this->quietly(function () use ($command, $exitCode): void {
            if ($exitCode <= 1 || preg_match("/artisan'? '?([a-z0-9:_-]+)/", $command, $m) !== 1) {
                return;
            }

            $told = CrashReport::query()->where('kind', 'command')->where('place', $m[1])->where('last_at', '>=', now()->subMinutes(15))->exists();

            if (! $told) {
                $this->failure('command', 'ScheduledCommandStopped', "exit code {$exitCode}", $m[1], [(string) $exitCode]);
            }
        });
    }

    /** A one-click app that could not be set up. A site with the customer's own code is not our error. */
    public function siteSetupFailed(Application $application, Throwable $e): void
    {
        $this->quietly(function () use ($application, $e): void {
            $type = app(SiteTypeManager::class)->find((string) $application->site_type);

            if ($type?->method() === 'one_click') {
                // Mostly a code; for a compose file it is what Docker said about it.
                $reason = $e instanceof ProvisioningFailedException ? (string) $e->reason : '';

                $this->setup($type->name(), $this->errors->codes($e), ErrorDescription::reference($e), $this->errors->of($e)['exception']['values'],
                    str_contains($reason, ' ') ? $this->text->clean($reason) : null);
            }
        });
    }

    /** PHP, Node, a database server or a tool that could not be installed. */
    public function installFailed(string $runtime, string $version, ?string $extension, string $reason, string $reference): void
    {
        $this->quietly(fn () => $this->setup($this->text->clean(trim("{$runtime} {$version} {$extension}"), 60), ['reason' => $reason], $reference));
    }

    public function updateFailed(PanelUpdate $update): void
    {
        $this->quietly(function () use ($update): void {
            $reason = self::code((string) $update->reason);
            $log = app(PanelUpdateOutput::class)->read($update)['content'];

            $this->failure('update', 'PanelUpdateFailed', "{$update->from_version} to {$update->to_version}, step {$reason}".($update->rolled_back ? ', back on the old version' : ''), 'panel update', [$reason, (string) $update->to_version],
                ['from' => (string) $update->from_version, 'to' => (string) $update->to_version, 'step' => $reason],
                ['log' => $log === '' ? null : $this->text->cleanLog($log, 6000)]);
        });
    }

    /**
     * A page of the interface that crashed, as the interface tells it.
     *
     * @param  array{name: string, message?: ?string, stack?: ?string, page?: ?string, side?: ?string}  $crash
     * @param  int  $user  whose browser it was; only to share out the places of a day, it isn't noted
     */
    public function pageCrashed(array $crash, int $user): void
    {
        $this->afterTheAnswer(function () use ($crash, $user): void {
            $page = app(PageCrash::class)->describe($crash);

            $this->note('page', $page['type'].': '.$page['message'], $page['page'], [$page['type'], $page['message'], $page['page']], [
                'platform' => 'javascript',
                'exception' => ['values' => [['type' => $page['type'], 'value' => $page['message'], 'stacktrace' => ['frames' => $page['frames']]]]],
                'tags' => ['side' => $page['side']],
            ], $user);
        });
    }

    /** @param  array<mixed>  $values  what belongs to this error and must not leave */
    private function error(string $kind, Throwable $e, string $place, array $values = []): void
    {
        $reference = ErrorDescription::reference($e);

        if (isset($this->seen[$e]) || ($reference !== null && isset($this->references[$reference]))
            || in_array($this->errors->codes($e)['reason'] ?? null, self::CONDITIONS, true) || ! $this->crashReports->enabled()) {
            return;
        }

        $this->seen[$e] = true;

        if ($reference !== null) {
            $this->references[$reference] = true;
        }

        $this->text->withhold($values);
        $error = $this->errors->of($e);
        $this->text->withhold([]);

        $this->note($kind, class_basename($error['type']).($error['message'] === '' ? '' : ': '.$error['message']), $place, $error['fingerprint'], [
            'platform' => 'php',
            'exception' => $error['exception'],
            'tags' => $this->errors->codes($e),
            'extra' => $error['extra'],
        ]);
    }

    /**
     * @param  array<string, string>  $codes
     * @param  list<array<string, mixed>>  $exceptions  as {@see ErrorDescription} gives them
     * @param  string|null  $reason  in words
     */
    private function setup(string $what, array $codes, ?string $reference, array $exceptions = [], ?string $reason = null): void
    {
        $codes = array_map(self::code(...), $codes);

        if (in_array($codes['reason'] ?? null, self::CONDITIONS, true) || ($reference !== null && isset($this->references[$reference]))) {
            return;
        }

        if ($reference !== null) {
            $this->references[$reference] = true;
        }

        $words = implode(', ', array_map(fn (string $name, string $code): string => "{$name} {$code}", array_keys($codes), $codes));

        $this->failure('setup', 'SetupFailed', trim("{$what}, {$words}", ', '), $what, [$what, ...array_values($codes)], ['app' => $what, ...$codes], [
            'reason' => $reason,
            'operation' => $this->commands->describe($reference, ours: true),
        ], $exceptions);
    }

    /**
     * Something that failed, under a name of its own: there is no exception, or its class says too little.
     *
     * @param  list<string>  $fingerprint
     * @param  array<string, string>  $tags
     * @param  array<string, mixed>  $extra
     * @param  list<array<string, mixed>>  $exceptions  those behind it, the last one is the failure itself
     */
    private function failure(string $kind, string $type, string $message, string $place, array $fingerprint, array $tags = [], array $extra = [], array $exceptions = []): void
    {
        $last = array_pop($exceptions) ?? [];

        $this->note($kind, "{$type}: {$message}", $place, [$type, ...$fingerprint], [
            'platform' => 'php',
            'exception' => ['values' => [...$exceptions, [...$last, 'type' => $type, 'value' => $message]]],
            'tags' => $tags,
            'extra' => array_filter($extra, fn ($value): bool => $value !== null),
        ]);
    }

    /**
     * @param  list<string>  $fingerprint
     * @param  array<string, mixed>  $event
     */
    private function note(string $kind, string $title, string $place, array $fingerprint, array $event, ?int $user = null): void
    {
        if (! $this->crashReports->enabled()) {
            return;
        }

        $hash = sha1(implode("\n", $fingerprint));

        $this->withoutWaiting(fn () => DB::transaction(function () use ($kind, $title, $place, $hash, $event, $user): void {
            $same = CrashReport::query()->where('fingerprint', $hash);

            $waiting = (clone $same)->whereNull('sent_at')->first();

            if ($waiting !== null) {
                $waiting->happenedAgain();

                return;
            }

            $sent = (clone $same)->max('sent_at');

            if ($sent === null && $this->enoughForToday($kind, $user)) {
                return;
            }

            $facts = $this->server->facts();
            $id = str_replace('-', '', (string) Str::uuid());

            CrashReport::create([
                'event_id' => $id,
                'fingerprint' => $hash,
                'kind' => $kind,
                'title' => Str::limit($title, 250),
                'place' => Str::limit($place, 250) ?: null,
                // Complete from the start: what waits is what will be sent.
                'event' => array_filter([
                    'event_id' => $id,
                    'timestamp' => now()->toIso8601ZuluString(),
                    'platform' => $event['platform'],
                    'level' => 'error',
                    'release' => $facts['release'],
                    'environment' => in_array(config('app.env'), ['production', 'staging', 'local', 'testing'], true) ? config('app.env') : 'other',
                    'transaction' => $place,
                    'user' => ['id' => $this->crashReports->panelId()],
                    'fingerprint' => [$hash],
                    'exception' => $event['exception'],
                    'tags' => ['kind' => $kind, ...$facts['tags'], ...($event['tags'] ?? [])],
                    'contexts' => $facts['contexts'],
                    'extra' => [...($event['extra'] ?? []), 'times' => 1, 'first' => now()->toIso8601ZuluString()],
                ], fn ($value): bool => $value !== null && $value !== '' && $value !== []),
                'times' => 1,
                'first_at' => now(),
                'last_at' => now(),
                // Once a day at most.
                'send_after' => $sent === null ? now() : max(now(), now()->parse($sent)->addDay()),
            ]);
        }));
    }

    /**
     * The panel waits up to 15 seconds for SQLite's write lock. An error that comes from just that lock must
     * not hold a worker for the same time again.
     */
    private function withoutWaiting(callable $write): void
    {
        $database = DB::connection();

        if ($database->getDriverName() !== 'sqlite') {
            $write();

            return;
        }

        $database->statement('PRAGMA busy_timeout = 1500');

        try {
            $write();
        } finally {
            $database->statement('PRAGMA busy_timeout = '.(int) $database->getConfig('busy_timeout'));
        }
    }

    private function enoughForToday(string $kind, ?int $user): bool
    {
        $today = CrashReport::query()->where('first_at', '>=', now()->subDay());

        if ((clone $today)->count() >= (int) config('crash_reports.per_day')) {
            return true;
        }

        if ($kind !== 'page') {
            return false;
        }

        $key = "crash-reports.pages.{$user}";
        Cache::add($key, 0, now()->addDay());

        return $today->where('kind', 'page')->count() >= (int) config('crash_reports.pages_per_day')
            || Cache::increment($key) > (int) config('crash_reports.pages_per_user');
    }

    /**
     * The command of ours that threw it, or null: a command somebody typed wrong, or one that is not ours.
     */
    private static function command(Throwable $e): ?string
    {
        $name = (string) ($_SERVER['argv'][1] ?? '');

        foreach ($e->getTrace() as $call) {
            if (str_starts_with($call['class'] ?? '', 'App\\Console\\Commands\\')) {
                return preg_match('/\A[a-z0-9:_-]{1,60}\z/', $name) === 1 ? $name : class_basename($call['class']);
            }
        }

        return null;
    }

    /** Nobody waits for a report: it is written when the answer has gone out. */
    private function afterTheAnswer(callable $note): void
    {
        $done = false;

        app()->terminating(function () use ($note, &$done): void {
            // Where one process answers several requests, this would run after each of them.
            if (! $done) {
                $done = true;
                $this->quietly($note);
            }
        });
    }

    private static function code(string $value): string
    {
        return preg_match('/\A[a-z0-9_.:-]{1,60}\z/', $value) === 1 ? $value : 'other';
    }

    private function quietly(callable $note): void
    {
        // An error while noting an error ends here, also when it is reported again on the way.
        if ($this->noting) {
            return;
        }

        $this->noting = true;

        try {
            $note();
        } catch (Throwable) {
            // The panel's own error log has the first error; losing its report is the smaller loss.
        } finally {
            $this->noting = false;
        }
    }
}
