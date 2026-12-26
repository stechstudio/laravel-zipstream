<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Routing\Middleware\ValidateSignature;
use STS\ZipStream\Facades\Zip;
use STS\ZipStream\Http\HandoffCallbackController;
use STS\ZipStream\Http\VerifyHandoffSignature;

// Outside the web group, so CSRF doesn't apply; the signature is the only check.
Route::post('_zipstream-callback', HandoffCallbackController::class)
    ->middleware(VerifyHandoffSignature::class)
    ->name('zipstream.handoff.callback');

// Used by `php artisan zipstream:handoff-check` to test the whole path through nginx.
Route::get('_zipstream-check', fn (Request $request) => Zip::create('handoff-check.zip')->addRaw('ok', 'check.txt')->handoff($request->query('server')))
    ->middleware(ValidateSignature::class)
    ->name('zipstream.handoff.check');
