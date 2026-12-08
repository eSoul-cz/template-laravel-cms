<?php

declare(strict_types=1);

namespace App\Infrastructure\Http\Middleware;

use App\Domain\Localization\Locale;
use App\Domain\Localization\SupportedLocales;
use App\Infrastructure\Localization\LocalizedRoutes;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\AcceptHeader;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the locale of the request, on every web request, before HandleInertiaRequests where the project has it (`bootstrap/app.php`, slot `web-middleware`).
 * Laravel stays the only authority: this is the one place that calls `App::setLocale()`, and the translators, the shared `locale` prop,
 * mails and generated URLs read it from there. A worker that does not apply its locale on every request answers in the previous one's.
 *
 * - A route under `Route::localized()` is answered in its own locale: `/kontakt` in the default one, `/en/kontakt` in `en`.
 * - A route that is not localized (the logged-in area, for example) is answered in the visitor's stored choice (`LocaleController`), or
 *   in the default locale.
 * - The one redirect: the default locale's `/` (when it is a localized route) goes to the visitor's stored choice or, without one, to the
 *   best `Accept-Language` match, when that is not the default. Every other URL is stable content and is never redirected.
 *
 * `Content-Language` names the locale of the answer, which the frontend reads to switch its catalog before it renders the page.
 */
final readonly class SetLocale
{
    /** The session key of the visitor's stored choice (the catalog form). */
    public const string SESSION_KEY = 'locale';

    public function __construct(
        private SupportedLocales $locales,
        private LocalizedRoutes $routes,
        private Application $app,
    ) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $routeLocale = $route instanceof Route ? $this->routes->localeOf($route) : null;

        if ($routeLocale !== null && $this->redirectsToVisitorLocale($request, $route, $routeLocale)) {
            $target = $this->visitorLocale($request);

            if ($target !== null && ! $this->locales->isDefault($target)) {
                // The query string as sent: `getQueryString()` sorts it.
                $query = $request->server->getString('QUERY_STRING');

                return new RedirectResponse($request->root() . '/' . $target->segment . ($query === '' ? '' : '?' . $query));
            }
        }

        $locale = $routeLocale ?? $this->storedLocale($request) ?? $this->locales->default;
        $this->app->setLocale($locale->segment);

        $response = $next($request);

        if ( ! $response->isRedirection()) {
            $response->headers->set('Content-Language', $locale->bcp47);
        }

        return $response;
    }

    private function redirectsToVisitorLocale(Request $request, Route $route, Locale $routeLocale): bool
    {
        return $request->isMethodSafe() && $route->uri() === '/' && $this->locales->isDefault($routeLocale);
    }

    private function visitorLocale(Request $request): ?Locale
    {
        return $this->storedLocale($request) ?? $this->acceptedLocale($request);
    }

    private function storedLocale(Request $request): ?Locale
    {
        if ( ! $request->hasSession()) {
            return null;
        }

        $code = $request->session()->get(self::SESSION_KEY);

        return is_string($code) ? $this->locales->find($code) : null;
    }

    /**
     * The first listed locale among the languages of the `Accept-Language` header, by quality. A language with `q=0` is one the visitor
     * refuses; `Request::getLanguages()` keeps it, so the header is read here.
     */
    private function acceptedLocale(Request $request): ?Locale
    {
        foreach (AcceptHeader::fromString($request->headers->get('Accept-Language'))->all() as $language) {
            if ($language->getQuality() <= 0.0) {
                continue;
            }

            $locale = $this->locales->findBySegment(strtolower(strtok($language->getValue(), '_-') ?: ''));

            if ($locale !== null) {
                return $locale;
            }
        }

        return null;
    }
}
