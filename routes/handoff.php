<?php

use Illuminate\Support\Facades\Route;
use STS\ZipStream\Http\HandoffCallbackController;
use STS\ZipStream\Http\VerifyHandoffSignature;

// Outside the web group, so CSRF doesn't apply; the signature is the only check.
Route::post('_zipstream-callback', HandoffCallbackController::class)
    ->middleware(VerifyHandoffSignature::class)
    ->name('zipstream.handoff.callback');
