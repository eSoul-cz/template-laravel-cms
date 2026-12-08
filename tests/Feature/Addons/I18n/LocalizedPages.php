<?php

declare(strict_types=1);

namespace Tests\Feature\Addons\I18n;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;

/**
 * The routes of the tests: a few pages under `Route::localized()`, one of them inside a named group (`account.`), and one outside it, on
 * the fixture catalog (FixtureCatalog). `fixture.home` takes over `/` for the test, which is what the redirect of `/` needs.
 */
trait LocalizedPages
{
    protected function localizedPages(): void
    {
        FixtureCatalog::install($this->app);

        Route::middleware('web')->group(static function (): void {
            Route::localized(static function (): void {
                Route::get('/', static fn (): string => Blade::render("@langText('fixture.title')"))->name('fixture.home');
                Route::get('fixture/page', static fn (): string => Blade::render("@langText('fixture.title')"))->name('fixture.page');
                Route::get('fixture/link', static fn (): string => URL::localizedRoute('fixture.page'))->name('fixture.link');
                Route::get('/{slug}', static fn (string $slug): string => 'slug:' . $slug)->name('fixture.slug');
            });

            Route::get('fixture/plain', static fn (): string => Blade::render("@langText('fixture.title')"))->name('fixture.plain');

            Route::name('account.')->group(static function (): void {
                Route::localized(static function (): void {
                    Route::get('fixture/account', static fn (): string => 'account')->name('fixture.account');
                });
            });
        });

        // Routes added after the application booted have to be looked up by name again.
        $this->app['router']->getRoutes()->refreshNameLookups();
    }
}
