<?php

declare(strict_types=1);

namespace App\Infrastructure\Localization;

use App\Domain\Localization\Locale;
use App\Domain\Localization\SupportedLocales;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Arr;
use InvalidArgumentException;

/**
 * Routes per locale (docs/i18n.md). `register()` is behind the `Route::localized()` macro: it defines the routes of a closure once per
 * locale, and everything else here reads them back.
 *
 * - The default locale has no prefix and keeps the route names of the closure (`contact`).
 * - Every other locale has its URL segment as prefix and as name prefix (`/en/contact`, `en.contact`).
 * - Each route carries its locale in the `locale` action key (the catalog form), which is what `SetLocale` reads.
 *
 * They are ordinary routes, so `route:cache` and the Wayfinder route files see every URL.
 */
final readonly class LocalizedRoutes
{
    /**
     * The action key of the name prefix of the groups around `Route::localized()` (`account.`). Laravel puts it before the locale's
     * name prefix (`account.contact`, `account.en.contact`), so a variant's name is built around it.
     */
    private const string OUTER_NAME = 'localized_outer_name';

    public function __construct(
        private Router $router,
        private UrlGenerator $urls,
        private SupportedLocales $locales,
        private Application $app,
    ) {}

    /**
     * Defines the routes of `$routes` once per locale. The prefixed locales go first: a route with a parameter in the first segment
     * (`/{page}`) of the default locale would otherwise take `/en` for itself.
     */
    public function register(Closure $routes): void
    {
        $default = $this->locales->default;
        $others = array_filter($this->locales->all, fn (Locale $locale): bool => ! $this->locales->isDefault($locale));
        $group = Arr::last($this->router->getGroupStack());
        $outer = is_array($group) && is_string($group['as'] ?? null) ? $group['as'] : '';

        foreach ([...$others, $default] as $locale) {
            $attributes = ['locale' => $locale->code, self::OUTER_NAME => $outer];

            if ( ! $this->locales->isDefault($locale)) {
                $attributes['prefix'] = $locale->segment;
                $attributes['as'] = $locale->segment . '.';
            }

            $this->router->group($attributes, $routes);
        }
    }

    /** The locale of this request: the one Laravel runs in, `SetLocale` has applied it. */
    public function current(): Locale
    {
        return $this->locales->findBySegment($this->app->getLocale()) ?? $this->locales->default;
    }

    /** The locale a localized route belongs to, or null for a route that is not under `Route::localized()`. */
    public function localeOf(Route $route): ?Locale
    {
        $code = $route->getAction('locale');

        return is_string($code) ? $this->locales->find($code) : null;
    }

    /** The route name of a locale's variant of `$name` (the name in the default locale, `account.contact` → `account.en.contact`). */
    public function nameFor(string $name, Locale $locale): string
    {
        if ($this->locales->isDefault($locale)) {
            return $name;
        }

        $outer = $this->outerName($this->router->getRoutes()->getByName($name));
        $outer = str_starts_with($name, $outer) ? $outer : '';

        return $outer . $locale->segment . '.' . substr($name, strlen($outer));
    }

    /**
     * The URL of a named route in a locale (the current one by default). A route that is not under `Route::localized()` has one URL
     * for every locale, so its plain name is used when the locale has no variant of its own.
     *
     * @param  array<array-key, mixed>  $parameters
     */
    public function url(string $name, array $parameters = [], bool $absolute = true, ?string $locale = null): string
    {
        $target = $locale === null ? $this->current() : $this->locales->find($locale);

        if ($target === null) {
            throw new InvalidArgumentException(sprintf('"%s" is not one of the listed locales.', $locale));
        }

        $localized = $this->nameFor($name, $target);
        $routes = $this->router->getRoutes();

        return $this->urls->route($routes->hasNamedRoute($localized) || ! $routes->hasNamedRoute($name) ? $localized : $name, $parameters, $absolute);
    }

    /**
     * The URL of a localized route in another locale (parameters carried over as they are), or null when the route is not under
     * `Route::localized()` or has no variant in that locale.
     */
    public function variantUrl(Route $route, Locale $locale): ?string
    {
        $current = $this->localeOf($route);
        $name = $route->getName();

        if ($current === null || $name === null) {
            return null;
        }

        $base = $this->baseName($route, $name, $current);
        $variant = $this->nameFor($base, $locale);

        return $this->router->getRoutes()->hasNamedRoute($variant) ? $this->urls->route($variant, Arr::only($route->originalParameters(), $route->parameterNames()), true) : null;
    }

    /**
     * The `hreflang` alternates of a localized route: its URL in every locale that has the route, then `x-default` (the default
     * locale's URL). Parameters are carried over as they are, so a page whose slug differs per locale builds its own list.
     *
     * @return list<array{hreflang: string, url: string}>
     */
    public function alternates(Route $route): array
    {
        $alternates = [];

        foreach ($this->locales->all as $locale) {
            $url = $this->variantUrl($route, $locale);

            if ($url !== null) {
                $alternates[] = ['hreflang' => $locale->bcp47, 'url' => $url];
            }
        }

        $default = $this->variantUrl($route, $this->locales->default);

        if ($default !== null) {
            $alternates[] = ['hreflang' => 'x-default', 'url' => $default];
        }

        return $alternates;
    }

    /** The name of a route in the default locale, from its name in `$locale` (`account.en.contact` → `account.contact`). */
    private function baseName(Route $route, string $name, Locale $locale): string
    {
        if ($this->locales->isDefault($locale)) {
            return $name;
        }

        $outer = $this->outerName($route);

        return $outer . substr($name, strlen($outer . $locale->segment . '.'));
    }

    /** The name prefix of the groups around the `Route::localized()` that defined `$route` (empty without one, or for another route). */
    private function outerName(?Route $route): string
    {
        $outer = $route?->getAction(self::OUTER_NAME);

        return is_string($outer) ? $outer : '';
    }
}
