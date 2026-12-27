<?php

namespace App\Services\CrashReports;

use App\Models\CrashReport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Hands the noted errors in at the receiving project (GlitchTip or Sentry), and forgets old ones.
 */
class CrashReportSender
{
    /** In one go; the rest waits for the next. */
    private const AT_ONCE = 10;

    public function __construct(private CrashReports $crashReports) {}

    /** Whether there is anything to send or to forget, without starting a process for it. */
    public static function due(): bool
    {
        return CrashReport::query()->whereNull('sent_at')->where('send_after', '<=', now())->exists() || self::old()->exists();
    }

    /** How many were sent. */
    public function send(): int
    {
        self::old()->delete();

        $address = $this->crashReports->enabled() ? $this->crashReports->address() : null;

        if ($address === null) {
            return 0;
        }

        $sent = 0;

        foreach (CrashReport::query()->whereNull('sent_at')->where('send_after', '<=', now())->orderBy('id')->limit(self::AT_ONCE)->get() as $report) {
            // Written down before it goes out, so that the panel shows exactly this.
            $report->event = [
                'event_id' => $report->event_id,
                'timestamp' => $report->last_at->toIso8601ZuluString(),
                ...array_diff_key($report->event, ['event_id' => 0, 'timestamp' => 0]),
                'extra' => [
                    ...($report->event['extra'] ?? []),
                    'times' => $report->times,
                    'first' => $report->first_at->toIso8601ZuluString(),
                ],
            ];

            $answer = $this->handIn($address, $report);

            if ($answer?->successful()) {
                $report->sent_at = now();
                $report->save();
                $sent++;

                continue;
            }

            // Refused for what it is: trying again would not change that.
            if (in_array($answer?->status(), [400, 413, 422], true)) {
                $report->delete();

                continue;
            }

            $report->attempts++;
            $report->send_after = now()->addMinutes(min(1440, 10 * 2 ** min($report->attempts - 1, 10)));
            $wait = (int) $answer?->header('Retry-After');

            if ($wait > 0) {
                $report->send_after = max($report->send_after, now()->addSeconds(min($wait, 86400)));
            }

            $report->save();

            // Nobody there, or too busy for us: the others would fare the same.
            break;
        }

        return $sent;
    }

    /** @param  array{url: string, key: string}  $address */
    private function handIn(array $address, CrashReport $report): ?Response
    {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $lines = [['event_id' => $report->event_id, 'sent_at' => now()->toIso8601ZuluString()], ['type' => 'event'], $report->event];

        try {
            return Http::withHeaders([
                'X-Sentry-Auth' => "Sentry sentry_version=7, sentry_client=panel-crash-reports/1, sentry_key={$address['key']}",
                'User-Agent' => 'panel-crash-reports',
            ])
                ->withBody(implode("\n", array_map(fn (array $line): string => json_encode($line, $flags), $lines))."\n", 'application/x-sentry-envelope')
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(15)
                ->post($address['url']);
        } catch (Throwable) {
            return null;
        }
    }

    /** @return Builder<CrashReport> */
    private static function old(): Builder
    {
        return CrashReport::query()->where(fn ($query) => $query
            ->where('sent_at', '<', now()->subDays((int) config('crash_reports.keep_days')))
            ->orWhere(fn ($query) => $query->whereNull('sent_at')->where('first_at', '<', now()->subDays((int) config('crash_reports.give_up_days')))));
    }
}
