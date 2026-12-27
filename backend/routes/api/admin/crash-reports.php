<?php

use App\Http\Controllers\API\Admin\CrashReportController;
use Illuminate\Support\Facades\Route;

/*
| Crash reports: the panel tells its makers about its own errors, once an administrator has said yes.
|
| Not for Central: the answer has to come from a person who runs this server.
*/

Route::get('/crash-reports', [CrashReportController::class, 'index']);

// For the question on the dashboard and the line on the Error Log: the answer without the reports.
Route::get('/crash-reports/setting', [CrashReportController::class, 'show']);
Route::put('/crash-reports/setting', [CrashReportController::class, 'update'])
    ->middleware(['not.central', 'throttle:10,1']);
