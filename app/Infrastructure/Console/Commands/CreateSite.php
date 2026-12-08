<?php

declare(strict_types=1);

namespace App\Infrastructure\Console\Commands;

use App\Application\Cms\CmsSettings;
use App\Domain\Cms\ContentLocale;
use App\Domain\Cms\SiteKey;
use App\Domain\Cms\SiteVariable;
use App\Infrastructure\Cms\FormOrigins;
use App\Infrastructure\Models\Site;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Creates a site with its default language and that language's settings. A new installation runs it once for its first
 * site (a single-site project never needs more); the data migration creates the site of content that existed before the
 * site model.
 */
final class CreateSite extends Command
{
    protected $signature = 'cms:site:create
        {key : [a-z0-9-], used in env names (CMS_SITE_<KEY>_*), the publisher alias publisher-<key> and admin URLs}
        {--name= : Name in the admin and of the settings (default: the key)}
        {--url= : Canonical origin of the site, e.g. https://example.com (default: APP_URL)}
        {--locale= : Default content language, e.g. cs (default: CMS_CONTENT_LOCALE, else APP_LOCALE)}';

    protected $description = 'Create a site of the CMS.';

    public function handle(): int
    {
        $key = (string) $this->argument('key');

        if ( ! SiteKey::isValid($key)) {
            $this->error('The key may contain only a-z, 0-9 and single hyphens, at most ' . SiteKey::MAX_LENGTH . ' characters.');

            return self::FAILURE;
        }

        if (Site::query()->where('key', $key)->exists()) {
            $this->error("A site with the key {$key} exists.");

            return self::FAILURE;
        }

        $option = $this->option('url');
        $url = rtrim(is_string($option) && $option !== '' ? $option : config()->string('app.url'), '/');

        if (filter_var($url, FILTER_VALIDATE_URL) === false || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            $this->error('The URL must be an http(s) origin, e.g. https://example.com.');

            return self::FAILURE;
        }

        $other = resolve(FormOrigins::class)->claimedBy($url);

        if ($other !== null) {
            $this->error("The origin of {$url} belongs to the site {$other->key}: give this site its own --url.");

            return self::FAILURE;
        }

        $option = $this->option('locale');
        $locale = ContentLocale::normalise(is_string($option) && $option !== '' ? $option : CmsSettings::contentLocale());

        if ( ! ContentLocale::isValid($locale)) {
            $this->error('The language must be a language code (cs, en, de-at).');

            return self::FAILURE;
        }

        $name = is_string($this->option('name')) && $this->option('name') !== '' ? $this->option('name') : $key;
        $site = DB::transaction(static function () use ($key, $name, $url, $locale): Site {
            $site = Site::query()->create(['key' => $key, 'name' => $name, 'url' => $url]);
            $site->addLocale($locale);

            return $site;
        });

        $this->info("Created the site {$site->key} ({$site->url}) in {$locale}.");
        $this->line('Set its secrets in the environment of the CMS:');

        foreach (SiteVariable::cases() as $variable) {
            $this->line('  ' . $variable->envName($site->key));
        }

        return self::SUCCESS;
    }
}
