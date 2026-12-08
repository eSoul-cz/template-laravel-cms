<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

Route::get('/', fn () => view('welcome'));

// @esoul-addon i18n
Route::post('/locale', \App\Infrastructure\Http\Controllers\LocaleController::class)->name('locale.update');
// @esoul-addon-end i18n
// @esoul-slot routes
