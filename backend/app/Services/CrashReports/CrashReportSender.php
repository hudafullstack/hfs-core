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
        return self::waiting()->exists() || self::old()->exists();
    }

    /** How many were sent. */
    public function send(): int
    {
        self::old()->delete();

        // Not more than so many a day, also when many old errors come back at once.
        $left = min(self::AT_ONCE, (int) config('crash_reports.per_day') - CrashReport::query()->where('sent_at', '>=', now()->subDay())->count());
        $sent = 0;

        while ($sent < $left) {
            $report = self::waiting()->orderBy('id')->first();

            // Asked before each one: the administrator can say no at any moment, and so can Central.
            if ($report === null || ! $this->crashReports->enabled(sure: true) || ($address = $this->crashReports->address()) === null) {
                break;
            }

            // Written down first: whatever happens next, the administrator can read what has gone out.
            $report->sent_at = now();
            $report->save();

            $answer = $this->handIn($address, $report);

            // Refused for what it is, it was sent all the same, and trying again would not change the answer.
            if ($answer?->successful() || in_array($answer?->status(), [400, 413, 422], true)) {
                $sent++;

                continue;
            }

            $this->later($report, $answer);

            // Nobody there, or too busy for us: the others would fare the same.
            break;
        }

        return $sent;
    }

    private function later(CrashReport $report, ?Response $answer): void
    {
        // In the meantime somebody has said no. It may have arrived all the same, so it stays listed as sent.
        if (! $this->crashReports->enabled()) {
            return;
        }

        $report->sent_at = null;
        $report->attempts++;
        $report->send_after = now()->addMinutes(min(1440, 10 * 2 ** min($report->attempts - 1, 10)));
        $wait = (int) $answer?->header('Retry-After');

        if ($wait > 0) {
            $report->send_after = max($report->send_after, now()->addSeconds(min($wait, 86400)));
        }

        $report->save();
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
    private static function waiting(): Builder
    {
        return CrashReport::query()->whereNull('sent_at')->where('send_after', '<=', now());
    }

    /** @return Builder<CrashReport> */
    private static function old(): Builder
    {
        return CrashReport::query()->where(fn ($query) => $query
            ->where('sent_at', '<', now()->subDays((int) config('crash_reports.keep_days')))
            ->orWhere(fn ($query) => $query->whereNull('sent_at')->where('first_at', '<', now()->subDays((int) config('crash_reports.give_up_days')))));
    }
}
