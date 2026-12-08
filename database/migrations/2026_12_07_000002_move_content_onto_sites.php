<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Moves an installation from before the site model onto its site: site 1 gets the key CMS_SITE_KEY (default: the application
 * name, slugged) and one language, CMS_CONTENT_LOCALE (default: APP_LOCALE), whose home page is the old `is_home` page. It
 * gets the existing settings row, every page (with its `sort`), the publishes and the form submissions, and every
 * administrator becomes its member. Every page gets that language and a translation key of its own. On a clean database it
 * creates nothing: `php artisan cms:site:create <key>` does.
 *
 * Then `is_home` and `sort` leave `pages` (the home is a property of a site's language, the order one of the page on a site),
 * and a slug is no longer unique across the database but per site and language (checked by `PageContent`).
 *
 * The rows that point at pages (`page_site`, the home page) are written after `pages` changed: on SQLite a column change
 * rebuilds the table, and inside a transaction the foreign keys stay on, so the rebuild would cascade into them.
 */
return new class extends Migration
{
    public function up(): void
    {
        $tables = ['pages', 'site_settings', 'publishes', 'form_submissions'];
        $migrating = array_filter($tables, static fn (string $table): bool => DB::table($table)->exists()) !== [];
        // No site yet: the historical rows move onto the site this migration creates. Else it runs again after a rollback of
        // this migration alone, and a row without a site (a deleted site's submission, a page) is not the new site's; only the
        // pages the single-site CMS wrote during the rollback (they have no language yet) are placed on it.
        $firstConversion = ! DB::table('sites')->exists();
        // A site that exists keeps its default language: that is what the pages without a language get.
        $locale = $migrating ? ($this->storedLocale() ?? $this->locale()) : null;
        $home = DB::table('pages')->where('is_home', true)->orderByRaw('deleted_at is not null')->orderBy('id')->value('id');
        /** @var array<int, int> $sorts page id => sort */
        $sorts = DB::table('pages')->when( ! $firstConversion, static fn (Builder $pages): Builder => $pages->whereNull('locale'))
            ->pluck('sort', 'id')->map(static fn (mixed $sort): int => is_numeric($sort) ? (int) $sort : 0)->all();

        // After a rollback of this migration alone the pages keep their language and translation key.
        DB::table('pages')->whereNull('locale')->update(['locale' => $locale]);

        foreach (DB::table('pages')->whereNull('translation_key')->pluck('id') as $pageId) {
            DB::table('pages')->where('id', $pageId)->update(['translation_key' => (string) Str::uuid()]);
        }

        Schema::table('pages', function (Blueprint $table): void {
            $table->string('locale', 12)->nullable(false)->change();
            $table->uuid('translation_key')->nullable(false)->change();
            $table->unique(['translation_key', 'locale']);
            $table->dropUnique(['slug']);
            $table->index('slug');
        });

        Schema::table('pages', function (Blueprint $table): void {
            $table->dropColumn(['is_home', 'sort']);
        });

        if ($locale !== null) {
            $this->createSiteOne($locale, is_numeric($home) ? (int) $home : null, $sorts, $firstConversion);
        }

        Schema::table('site_settings', function (Blueprint $table): void {
            $table->foreignId('site_id')->nullable(false)->change();
            $table->string('locale', 12)->nullable(false)->change();
            $table->unique(['site_id', 'locale']);
        });

        Schema::table('publishes', function (Blueprint $table): void {
            $table->foreignId('site_id')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        // The single-site schema has one page per slug: refuse before the first change rather than half-way.
        $shared = DB::table('pages')->select('slug')->groupBy('slug')->havingRaw('count(*) > 1')->orderBy('slug')->pluck('slug');

        if ($shared->isNotEmpty()) {
            throw new \RuntimeException('Rolling back needs one page per slug: rename or delete the pages with the slugs ' . $shared->implode(', ') . ' first (they are on other sites or in other languages).');
        }

        // The first site's order and default home page go back to the pages; a page on no site keeps 0 and false.
        $site = DB::table('sites')->orderBy('id')->first();
        $sorts = $site === null ? [] : DB::table('page_site')->where('site_id', $site->id)->pluck('sort', 'page_id')->all();
        $home = $site === null ? null : DB::table('site_locales')->where('site_id', $site->id)->where('position', 0)->value('home_page_id');

        Schema::table('publishes', function (Blueprint $table): void {
            $table->foreignId('site_id')->nullable()->change();
        });

        Schema::table('site_settings', function (Blueprint $table): void {
            $table->dropUnique(['site_id', 'locale']);
            $table->foreignId('site_id')->nullable()->change();
            $table->string('locale', 12)->nullable()->change();
        });

        Schema::table('pages', function (Blueprint $table): void {
            $table->boolean('is_home')->default(false);
            $table->unsignedInteger('sort')->default(0);
        });

        Schema::table('pages', function (Blueprint $table): void {
            $table->dropUnique(['translation_key', 'locale']);
            $table->dropIndex(['slug']);
            $table->unique('slug');
            $table->string('locale', 12)->nullable()->change();
            $table->uuid('translation_key')->nullable()->change();
        });

        foreach ($sorts as $pageId => $sort) {
            DB::table('pages')->where('id', $pageId)->update(['sort' => $sort]);
        }

        DB::table('pages')->where('id', $home)->update(['is_home' => true]);
    }

    /**
     * Site 1 and what moves onto it. It may exist already (this migration alone was rolled back and runs again): then it is
     * reused, and only rows without a site move onto it. The submissions are given a site only on the first conversion (no
     * site existed): afterwards a submission without a site belongs to a site that was deleted. `$sorts` holds the pages to
     * place: all of them on the first conversion, then only the ones written by the single-site CMS during the rollback.
     *
     * @param  array<int, int>  $sorts  page id => sort
     */
    private function createSiteOne(string $locale, ?int $home, array $sorts, bool $firstConversion): void
    {
        $settings = DB::table('site_settings')->orderBy('id')->first();
        $origins = array_values(array_filter((array) config('cms.forms.allowed_origins', []), is_string(...)));
        $key = $this->siteKey();
        $name = is_object($settings) && is_string($settings->site_name) && $settings->site_name !== '' ? $settings->site_name : (string) config('app.name');
        $now = now();
        $existing = DB::table('sites')->where('key', $key)->value('id');

        $siteId = is_numeric($existing) ? (int) $existing : DB::table('sites')->insertGetId([
            'key' => $key,
            'name' => $name,
            // The site's origin was the first allowed form origin; without one the application's URL is a placeholder to correct in the admin.
            'url' => rtrim($origins[0] ?? (string) config('app.url'), '/'),
            'extra_origins' => count($origins) > 1 ? json_encode(array_slice($origins, 1), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if (DB::table('site_locales')->where('site_id', $siteId)->where('locale', $locale)->exists()) {
            DB::table('site_locales')->where('site_id', $siteId)->where('locale', $locale)->whereNull('home_page_id')->update(['home_page_id' => $home]);
        } else {
            DB::table('site_locales')->insert([
                'site_id' => $siteId,
                'locale' => $locale,
                'position' => 0,
                'home_page_id' => $home,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // `SiteSetting::current()` read the first row; any other row was never used.
        if (is_object($settings) && $settings->site_id === null) {
            DB::table('site_settings')->where('id', $settings->id)->update(['site_id' => $siteId, 'locale' => $locale]);
        } elseif ( ! DB::table('site_settings')->where('site_id', $siteId)->exists()) {
            DB::table('site_settings')->insert(['site_id' => $siteId, 'locale' => $locale, 'site_name' => $name, 'created_at' => $now, 'updated_at' => $now]);
        }

        DB::table('site_settings')->whereNull('site_id')->delete();

        foreach (array_chunk($sorts, 500, true) as $chunk) {
            DB::table('page_site')->insertOrIgnore(array_map(
                static fn (int $pageId, int $sort): array => ['page_id' => $pageId, 'site_id' => $siteId, 'sort' => $sort, 'in_menu' => true],
                array_keys($chunk),
                $chunk,
            ));
        }

        DB::table('publishes')->whereNull('site_id')->update(['site_id' => $siteId]);
        // Only the first conversion gives the historical submissions a site. Later a submission without a site is one whose
        // site was deleted (`nullOnDelete`: it outlives its site) and stays so; it is not moved onto this one.
        if ($firstConversion) {
            DB::table('form_submissions')->whereNull('site_id')->update(['site_id' => $siteId]);
        }

        DB::table('site_user')->insertOrIgnoreUsing(
            ['site_id', 'user_id'],
            DB::table('users')->where('is_admin', true)->select([DB::raw((int) $siteId), 'id']),
        );
    }

    /** The key of site 1: CMS_SITE_KEY, else the application name, slugged. */
    private function siteKey(): string
    {
        return Str::limit(Str::slug((string) (config('cms.site_key') ?: config('app.name'))), 40, '') ?: 'site';
    }

    /** The default language (position 0) of site 1 when it exists already. */
    private function storedLocale(): ?string
    {
        $siteId = DB::table('sites')->where('key', $this->siteKey())->value('id');
        $locale = is_numeric($siteId) ? DB::table('site_locales')->where('site_id', $siteId)->where('position', 0)->value('locale') : null;

        return is_string($locale) ? $locale : null;
    }

    /** CMS_CONTENT_LOCALE, else APP_LOCALE, as a content language code (`en_US` becomes `en-us`). */
    private function locale(): string
    {
        $locale = strtolower(str_replace('_', '-', (string) (config('cms.content_locale') ?: config('app.locale'))));

        if (preg_match('/^[a-z]{2}(-[a-z]{2})?$/', $locale) !== 1) {
            throw new \RuntimeException("The content language \"{$locale}\" is not a language code (cs, en, de-at): set CMS_CONTENT_LOCALE.");
        }

        return $locale;
    }
};
