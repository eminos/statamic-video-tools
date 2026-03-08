<?php

use Eminos\StatamicVideoTools\Http\Controllers\VideoToolsController;
use Illuminate\Support\Facades\Route;

Route::prefix('video-tools')->group(function () {
    Route::get('status', [VideoToolsController::class, 'status'])
        ->name('video-tools.status');

    Route::post('rerun-preset', [VideoToolsController::class, 'rerunPreset'])
        ->name('video-tools.rerun-preset');

    Route::post('rerun-all', [VideoToolsController::class, 'rerunAll'])
        ->name('video-tools.rerun-all');

    Route::post('generate-transcription', [VideoToolsController::class, 'generateTranscription'])
        ->name('video-tools.generate-transcription');
});
