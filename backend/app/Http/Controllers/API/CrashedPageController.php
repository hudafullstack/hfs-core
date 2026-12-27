<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\CrashedPageRequest;
use App\Services\CrashReports\CrashReporter;
use Illuminate\Http\Response;

class CrashedPageController extends Controller
{
    /** The same answer whether or not crash reports are on: that is nobody's business but the administrators'. */
    public function __invoke(CrashedPageRequest $request, CrashReporter $reporter): Response
    {
        $crash = $request->validated();
        app()->terminating(fn () => $reporter->pageCrashed($crash));

        return response()->noContent();
    }
}
