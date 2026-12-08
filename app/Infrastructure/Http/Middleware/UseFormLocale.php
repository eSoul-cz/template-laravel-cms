<?php

declare(strict_types=1);

namespace App\Infrastructure\Http\Middleware;

use App\Domain\Cms\ContentLocale;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The form endpoint answers in the language of the page the visitor posted from (ADR-0012 Decision 8): the frontend posts it
 * as `locale`. The translations are looked up by its language (`de-at` reads `lang/de`); without `locale` the answer is in APP_LOCALE,
 * and a language without translations falls back to APP_FALLBACK_LOCALE. The template ships `lang/cs` and `lang/en`.
 */
final readonly class UseFormLocale
{
    /** The posted `locale` as a content language code, or null when it is missing or not one. */
    public static function of(Request $request): ?string
    {
        $locale = $request->input('locale');
        $locale = is_string($locale) ? ContentLocale::normalise($locale) : '';

        return ContentLocale::isValid($locale) ? $locale : null;
    }

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $locale = self::of($request);

        if ($locale !== null) {
            app()->setLocale(explode('-', $locale)[0]);
        }

        return $next($request);
    }
}
