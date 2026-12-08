<?php

declare(strict_types=1);

namespace App\Infrastructure\Http\Middleware;

use App\Application\Cms\SiteSecrets;
use App\Domain\Cms\SiteVariable;
use App\Infrastructure\Models\Site;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer token of a site, `CMS_SITE_<KEY>_EXPORT_TOKEN` for the export and `CMS_SITE_<KEY>_CALLBACK_TOKEN` for the callback
 * (the middleware parameter is the App\Domain\Cms\SiteVariable value). The token chooses the site, which the request then
 * carries for the controller ({@see self::site()}). No site with the token set disables the endpoint (404); a token of no
 * site answers 401.
 */
final readonly class AuthenticateCmsToken
{
    private const string ATTRIBUTE = 'cms.site';

    public function __construct(private SiteSecrets $secrets) {}

    /** The site the request's token belongs to. */
    public static function site(Request $request): Site
    {
        $site = $request->attributes->get(self::ATTRIBUTE);

        if ( ! $site instanceof Site) {
            abort(404);
        }

        return $site;
    }

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next, string $variable): Response
    {
        $variable = SiteVariable::from($variable);
        $sites = Site::query()->get();
        // The `key` attributes, not collection keys: PHP turns an array key "123" into an int.
        $configured = array_values(array_filter(
            $sites->map(static fn (Site $site): string => $site->key)->all(),
            fn (string $key): bool => $this->secrets->value($key, $variable) !== null,
        ));

        if ($configured === []) {
            return response()->json(['message' => 'not found'], 404);
        }

        $given = $request->bearerToken();
        $siteKey = is_string($given) && $given !== '' ? $this->secrets->siteKeyFor($variable, $given, $configured) : null;

        if ($siteKey === null) {
            return response()->json(['message' => 'unauthorized'], 401);
        }

        $request->attributes->set(self::ATTRIBUTE, $sites->firstWhere('key', '===', $siteKey));

        return $next($request);
    }
}
