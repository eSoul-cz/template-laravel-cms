<?php

declare(strict_types=1);

namespace App\Infrastructure\Http\Controllers;

use App\Domain\Localization\SupportedLocales;
use App\Infrastructure\Http\Middleware\SetLocale;
use App\Infrastructure\Localization\LocalizedRoutes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The language switch (`POST /locale`): stores the visitor's choice in the session and sends them back to the page they came from, in
 * the chosen locale: the same route's variant for a page under `Route::localized()`, the same URL for any other page (which then
 * answers in the stored choice). The locale is validated against the list of `lang/locales.json`.
 */
final readonly class LocaleController
{
    public function __construct(private SupportedLocales $locales, private LocalizedRoutes $routes, private Router $router) {}

    public function __invoke(Request $request): RedirectResponse
    {
        $request->validate([
            'locale' => ['required', 'string', Rule::in($this->locales->codes())],
        ]);
        $locale = $this->locales->find($request->string('locale')->toString());
        assert($locale !== null);

        $request->session()->put(SetLocale::SESSION_KEY, $locale->code);

        // `/` is the one URL every project has: it answers in the stored choice (SetLocale), so a visitor who came from nowhere
        // known, from another host or from a `Referer` that is not a URL (`http://:80`), starts there.
        $previous = $request->headers->get('referer');
        if ($previous === null || $previous === '') {
            return redirect()->to('/');
        }

        try {
            $page = Request::create($previous);
        } catch (BadRequestException) {
            return redirect()->to('/');
        }
        if ($page->getHost() !== $request->getHost()) {
            return redirect()->to('/');
        }

        try {
            $route = $this->router->getRoutes()->match($page);
        } catch (HttpExceptionInterface) {
            return redirect()->to($previous);
        }

        $url = $this->routes->variantUrl($route, $locale);
        $query = $page->getQueryString();

        return redirect()->to($url === null ? $previous : ($query === null ? $url : $url . '?' . $query));
    }
}
