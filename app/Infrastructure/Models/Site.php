<?php

declare(strict_types=1);

namespace App\Infrastructure\Models;

use App\Application\Cms\ContentChanges;
use App\Infrastructure\Models\Concerns\ReadsPlacement;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A website the CMS publishes. One site in one language is the N=1 case of the model: a single-site project has exactly one
 * row. Each site has its languages (`site_locales`, the first is the default, each with its home page), its settings per
 * language, its pages (`page_site`, with their order and menu flag on this site), its publishes and its form submissions;
 * its secrets are env variables `CMS_SITE_<KEY>_*` (App\Domain\Cms\SiteVariable).
 *
 * @property int $id
 * @property string $key [a-z0-9-], unique
 * @property string $name
 * @property string $url the canonical origin (https://example.com)
 * @property list<string>|null $extra_origins further origins of the site (www, an old domain)
 * @property bool $auto_publish_paused a rollback holds automatic publishing until an administrator resumes it (CurrentPublish::autoPublishPaused())
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, SiteLocale> $locales
 * @property-read Collection<int, SiteSetting> $settings
 * @property-read Collection<int, Page> $pages
 * @property-read Collection<int, User> $users
 */
#[Fillable(['key', 'name', 'url', 'extra_origins', 'auto_publish_paused'])]
class Site extends Model
{
    use ReadsPlacement;

    /**
     * The languages of the site, the default first.
     *
     * @return HasMany<SiteLocale, $this>
     */
    public function locales(): HasMany
    {
        return $this->hasMany(SiteLocale::class)->orderBy('position');
    }

    /** @return HasMany<SiteSetting, $this> */
    public function settings(): HasMany
    {
        return $this->hasMany(SiteSetting::class);
    }

    /**
     * The pages on this site (not the deleted ones), with the pivot `sort` and `in_menu`.
     *
     * @return BelongsToMany<Page, $this>
     */
    public function pages(): BelongsToMany
    {
        return $this->belongsToMany(Page::class)->withPivot(['sort', 'in_menu']);
    }

    /**
     * Who edits the site in the `scoped` mode; administrators edit every site.
     *
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    /** The default language; every site has one from its creation. */
    public function defaultLocale(): SiteLocale
    {
        return $this->locales()->where('position', 0)->first()
            ?? throw new LogicException("The site {$this->key} has no default language.");
    }

    /** The settings row of a language, created with the site's name when it is missing. */
    public function settingsFor(string $locale): SiteSetting
    {
        return $this->settings()->firstOrCreate(['locale' => $locale], ['site_name' => $this->name]);
    }

    /**
     * Adds a language at the end of the site's list (the default when it is the first one), with its settings.
     */
    public function addLocale(string $locale): SiteLocale
    {
        $position = $this->locales()->max('position');
        $added = $this->locales()->create(['locale' => $locale, 'position' => is_numeric($position) ? (int) $position + 1 : 0]);
        $this->settingsFor($locale);

        return $added;
    }

    /**
     * The canonical origin and the extra ones, as written (FormOrigins normalises them).
     *
     * @return list<string>
     */
    public function origins(): array
    {
        return array_values(array_filter([$this->url, ...($this->extra_origins ?? [])], static fn (string $origin): bool => $origin !== ''));
    }

    protected static function booted(): void
    {
        // The key, name and URL are the export's `site`.
        static::saved(static function (self $site): void {
            if ( ! $site->wasRecentlyCreated && $site->wasChanged(['key', 'name', 'url'])) {
                ContentChanges::touch($site->id);
            }
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'extra_origins' => 'array',
            'auto_publish_paused' => 'boolean',
        ];
    }
}
