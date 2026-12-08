<?php

declare(strict_types=1);

use App\Domain\Cms\SiteVariable;
use App\Infrastructure\Http\Controllers\ExportController;
use App\Infrastructure\Http\Controllers\PublishCallbackController;
use App\Infrastructure\Http\Controllers\PublisherStartController;
use App\Infrastructure\Http\Middleware\AuthenticateCmsToken;
use Illuminate\Support\Facades\Route;

// Prefix /cms-api and the IP allowlist come from CmsServiceProvider. Called by the build of a site (its publisher or
// Jenkins), never by a browser: no session, no CSRF. The bearer token chooses the site (CMS_SITE_<KEY>_*).
Route::get('v1/export', ExportController::class)
    ->middleware(AuthenticateCmsToken::class . ':' . SiteVariable::ExportToken->value)
    ->name('cms-api.export');

// After the build, the site's build reports the result of a publish of that site.
Route::post('v1/publishes/{publish}/status', PublishCallbackController::class)
    ->middleware(AuthenticateCmsToken::class . ':' . SiteVariable::CallbackToken->value)
    ->name('cms-api.publishes.status');

// A publisher reports the build it ran when it started (a code deploy): recorded as a publish with the trigger `start`.
Route::post('v1/publishes', PublisherStartController::class)
    ->middleware(AuthenticateCmsToken::class . ':' . SiteVariable::CallbackToken->value)
    ->name('cms-api.publishes.start');
