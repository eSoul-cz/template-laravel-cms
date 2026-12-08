<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Cms\SiteVariable;
use App\Infrastructure\Models\Site;

/** Sites and their env secrets for the tests: one site in one language is the usual case, as in a real single-site project. */
final class Sites
{
    public const string KEY = 'main';

    public const string EXPORT_TOKEN = 'export-secret';

    public const string CALLBACK_TOKEN = 'callback-secret';

    /** The site `main` in English, created on first use. */
    public static function main(): Site
    {
        return Site::query()->where('key', self::KEY)->first() ?? self::create(self::KEY);
    }

    /** @param  list<string>  $locales  the default first */
    public static function create(string $key, array $locales = ['en'], ?string $url = null, ?string $name = null): Site
    {
        $site = Site::query()->create(['key' => $key, 'name' => $name ?? ucfirst($key), 'url' => $url ?? "https://{$key}.example.com"]);

        foreach ($locales as $locale) {
            $site->addLocale($locale);
        }

        return $site->refresh();
    }

    /**
     * Sets a site's CMS_SITE_<KEY>_* variables as config/cms.php collects them from the environment.
     *
     * @param  array<value-of<SiteVariable>, string|null>  $values  null unsets a variable
     */
    public static function env(string $key, array $values): void
    {
        foreach ($values as $variable => $value) {
            config(['cms.site_env.' . SiteVariable::envKey($key) . '.' . $variable => $value]);
        }
    }

    /** The export and callback tokens of a site, the default values of this class. */
    public static function tokens(string $key = self::KEY, string $export = self::EXPORT_TOKEN, string $callback = self::CALLBACK_TOKEN): void
    {
        self::env($key, [SiteVariable::ExportToken->value => $export, SiteVariable::CallbackToken->value => $callback]);
    }
}
