<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use UAMSWeb\Aether\MediaEmbeds\Http\Controllers\CP\HealthTalkSyncController;

// Statamic loads this file inside the Control Panel's route group, which prefixes the
// path with the Control Panel route and the name with `statamic.cp.`. The path and name
// are the ones the UAMS site registered, so its dashboard button keeps posting here.
Route::post('podcasts/health-talk/sync', HealthTalkSyncController::class)->name('health-talk.sync');
