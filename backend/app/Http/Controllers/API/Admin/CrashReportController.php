<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CrashReportSettingRequest;
use App\Http\Resources\CrashReportResource;
use App\Models\CrashReport;
use App\Services\ActivityLogger;
use App\Services\CrashReports\CrashReports;
use Illuminate\Http\JsonResponse;

/**
 * The administrator's say over crash reports: the question, the switch, and everything that was sent.
 */
class CrashReportController extends Controller
{
    /** Reports listed at once, newest first. */
    private const LISTED = 50;

    public function index(CrashReports $crashReports): JsonResponse
    {
        abort_unless($crashReports->offered(), 404);

        $reports = CrashReport::query()->orderByDesc('last_at')->orderByDesc('id')->limit(self::LISTED)->get();

        return response()->json([
            'crash_reports' => [
                ...$this->setting($crashReports, true),
                // For somebody who asks us to delete what their panel has sent.
                'panel_id' => $crashReports->panelId(),
                'keep_days' => (int) config('crash_reports.keep_days'),
                'reports' => CrashReportResource::collection($reports)->resolve(),
            ],
        ]);
    }

    public function show(CrashReports $crashReports): JsonResponse
    {
        return response()->json(['crash_reports' => $this->setting($crashReports, $crashReports->offered())]);
    }

    public function update(CrashReportSettingRequest $request, CrashReports $crashReports, ActivityLogger $activity): JsonResponse
    {
        abort_unless($crashReports->offered(), 404);

        $yes = $request->boolean('enabled');
        $crashReports->decide($yes);

        // Two literal calls, so the activity placeholder check can read them.
        if ($yes) {
            $activity->log('setting.crash_reports_enabled');
        } else {
            $activity->log('setting.crash_reports_disabled');
        }

        return response()->json(['crash_reports' => $this->setting($crashReports, true)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function setting(CrashReports $crashReports, bool $offered): array
    {
        return [
            // False: this panel has no crash reports, so nothing about them is shown.
            'offered' => $offered,
            // null = nobody has answered yet; nothing is sent until somebody says yes.
            'enabled' => $offered ? $crashReports->answer() : null,
            'decided_at' => $offered ? $crashReports->decidedAt()?->format('d-m-Y H:i:s') : null,
            'sent' => $offered ? CrashReport::query()->whereNotNull('sent_at')->count() : 0,
        ];
    }
}
