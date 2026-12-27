<?php

namespace App\Services\CrashReports;

use App\Models\CrashReport;
use App\Services\Central\PanelBranding;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Whether this panel reports its own errors to the people who make it.
 *
 * Never without a yes: until an administrator has answered, nothing is noted and nothing is sent. A
 * white label has no crash reports at all, not even the question, because a reseller's customers do not
 * know who would receive them.
 */
class CrashReports
{
    public function __construct(private PanelBranding $branding) {}

    /** Whether there is anything to ask or to show: an address to send to, and our own name on the panel. */
    public function offered(): bool
    {
        return $this->address() !== null && ! $this->branding->isWhiteLabel();
    }

    /** The administrator's answer, null while there is none. */
    public function answer(): ?bool
    {
        $value = DB::table('settings')->where('id', 1)->value('crash_reports');

        return $value === null ? null : (bool) $value;
    }

    /**
     * Whether errors are noted now, and with `$sure` whether one may leave now: then Central is asked anew,
     * because its last word, from up to a week ago, is not enough. The answer first: the rest can take time.
     */
    public function enabled(bool $sure = false): bool
    {
        return $this->answer() === true && $this->address() !== null && ! $this->branding->isWhiteLabel($sure);
    }

    public function decidedAt(): ?CarbonImmutable
    {
        $value = DB::table('settings')->where('id', 1)->value('crash_reports_decided_at');

        return $value === null ? null : CarbonImmutable::parse($value);
    }

    /** The random number the reports of this panel carry; null before the first yes. */
    public function panelId(): ?string
    {
        return DB::table('settings')->where('id', 1)->value('crash_reports_panel_id');
    }

    public function decide(bool $yes): void
    {
        $values = ['crash_reports' => $yes, 'crash_reports_decided_at' => now(), 'updated_at' => now()];

        if ($yes && $this->panelId() === null) {
            $values['crash_reports_panel_id'] = (string) Str::uuid();
        }

        DB::table('settings')->updateOrInsert(['id' => 1], $values);

        if (! $yes) {
            // What was noted but not sent yet stays here for good.
            CrashReport::query()->whereNull('sent_at')->delete();
        }
    }

    /**
     * The receiving project, read from the DSN; null when there is none, or not over https.
     *
     * @return array{url: string, key: string}|null
     */
    public function address(): ?array
    {
        $dsn = parse_url((string) config('crash_reports.dsn'));

        if (! is_array($dsn) || ($dsn['scheme'] ?? '') !== 'https' || ! isset($dsn['host'], $dsn['user'], $dsn['path'])
            || preg_match('#\A(/.*)?/(\d+)\z#', $dsn['path'], $path) !== 1) {
            return null;
        }

        $host = $dsn['host'].(isset($dsn['port']) ? ':'.$dsn['port'] : '');

        return ['url' => "https://{$host}{$path[1]}/api/{$path[2]}/envelope/", 'key' => $dsn['user']];
    }
}
