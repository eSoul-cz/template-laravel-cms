<?php

declare(strict_types=1);

namespace App\Domain\Providers;

use App\Domain\Localization\SupportedLocales;
use App\Infrastructure\Localization\LocalizedRoutes;
use Closure;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the locales of `lang/locales.json` into the application (docs/i18n.md): `SupportedLocales` and `LocalizedRoutes` in the container, the
 * `Route::localized()` macro and the `URL::localizedRoute()` macro.
 */
final class LocalizationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Built from the configs `lang/locales.json` feeds, so `config:cache` keeps it: the file is read once, when the config is built.
        $this->app->singleton(SupportedLocales::class, static fn (): SupportedLocales => new SupportedLocales(
            config()->string('text-catalog.source_locale'),
            config()->string('lsr-translations.default_language'),
            config()->array('text-catalog.locales'),
        ));
        $this->app->singleton(LocalizedRoutes::class);

        // Macro closures are bound to the macroable, so they must not be static.
        Router::macro('localized', function (Closure $routes): void {
            app(LocalizedRoutes::class)->register($routes);
        });
        UrlGenerator::macro('localizedRoute', fn (string $name, array $parameters = [], bool $absolute = true, ?string $locale = null): string => app(LocalizedRoutes::class)->url($name, $parameters, $absolute, $locale));
    }
}
