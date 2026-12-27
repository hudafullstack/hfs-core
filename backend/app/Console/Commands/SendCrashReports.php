<?php

namespace App\Console\Commands;

use App\Enums\PanelUpdateStatus;
use App\Models\PanelUpdate;
use App\Services\CrashReports\CrashReports;
use App\Services\CrashReports\CrashReportSender;
use App\Services\Panel\PanelUpdateRunner;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Sends the crash reports that wait, and notices an update that failed while nobody was watching: its
 * outcome lies in a file until somebody asks, usually the update page.
 */
class SendCrashReports extends Command
{
    protected $signature = 'crash-reports:send';

    protected $description = 'Send the panel\'s own errors to its makers, if an administrator has agreed';

    /** Asked by the scheduler, so a panel with nothing to send doesn't start PHP for it. */
    public static function due(): bool
    {
        try {
            return CrashReportSender::due() || (app(CrashReports::class)->answer() === true && self::updates()->exists());
        } catch (Throwable) {
            // In the middle of an update the table may not be there yet.
            return false;
        }
    }

    public function handle(CrashReportSender $sender, PanelUpdateRunner $updates): int
    {
        self::updates()->get()->each(fn (PanelUpdate $update) => $updates->reconcile($update));

        $this->info("Sent: {$sender->send()}");

        return self::SUCCESS;
    }

    /** @return Builder<PanelUpdate> */
    private static function updates(): Builder
    {
        // One that got stuck for good isn't looked at for ever.
        return PanelUpdate::query()->whereIn('status', [PanelUpdateStatus::Pending, PanelUpdateStatus::Running])->where('created_at', '>=', now()->subDay());
    }
}
