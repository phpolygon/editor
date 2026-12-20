<?php

use App\Http\Controllers\EditorApiController;
use App\Http\Controllers\WindowController;
use Illuminate\Support\Facades\Route;

Route::prefix('editor')->group(function () {
    Route::post('/command', [EditorApiController::class, 'dispatch']);
    Route::post('/external', [WindowController::class, 'external']);
    Route::get('/state', [WindowController::class, 'state']);
    Route::post('/ui-state', [WindowController::class, 'pageState']);
    Route::get('/project', [EditorApiController::class, 'project']);
    Route::get('/project/recent', [EditorApiController::class, 'recentProjects']);
    Route::post('/project/open', [EditorApiController::class, 'openProject']);
    Route::get('/assets', [EditorApiController::class, 'assets']);
    Route::get('/assets/file', [EditorApiController::class, 'assetFile']);
    Route::post('/project/open-dialog', [EditorApiController::class, 'openProjectDialog']);
    Route::post('/project/pick-folder', [EditorApiController::class, 'pickFolder']);
    Route::post('/project/build-start', [EditorApiController::class, 'buildStart']);
    Route::get('/project/build-status', [EditorApiController::class, 'buildStatus']);
    Route::post('/project/play-start', [EditorApiController::class, 'playStart']);
    Route::get('/project/play-status', [EditorApiController::class, 'playStatus']);
    Route::get('/project/play-world', [EditorApiController::class, 'playWorld']);
    Route::post('/project/play-stop', [EditorApiController::class, 'playStop']);
    Route::post('/project/import', [EditorApiController::class, 'importProject']);
    Route::post('/project/import-dialog', [EditorApiController::class, 'importProjectDialog']);
    Route::post('/assets/browse', [EditorApiController::class, 'browseAsset']);
});
