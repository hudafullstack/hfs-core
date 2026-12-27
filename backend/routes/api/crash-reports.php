<?php

use App\Http\Controllers\API\CrashedPageController;
use Illuminate\Support\Facades\Route;

// From the interface itself, when one of its pages has crashed. The administrators' side is in admin/.
Route::post('/crash-reports/page', CrashedPageController::class)
    ->middleware(['auth:sanctum', 'throttle:5,1']);
