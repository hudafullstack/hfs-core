<?php

use App\Http\Controllers\API\Server\PanelDomainController;
use Illuminate\Support\Facades\Route;

Route::get('/panel/domain', [PanelDomainController::class, 'show'])
    ->middleware('permission:setting');
Route::post('/panel/domain', [PanelDomainController::class, 'update'])
    ->middleware('permission:setting,manage');
