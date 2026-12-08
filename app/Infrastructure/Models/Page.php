<?php

declare(strict_types=1);

namespace App\Infrastructure\Models;

use App\Application\Cms\ContentChanges;
use App\Domain\Cms\RevisionStatus;
use App\Infrastructure\Models\Concerns\ReadsPlacement;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A page of the static site, in one language (`locale`). The translations of a page are pages of their own that share its
 * `translation_key`, at most one per language. The home page of a site's language (`site_locales.home_page_id`) is rendered
 * at `/` (default language) or `/<locale>/`, the others at `/<slug>/` or `/<locale>/<slug>/`. A page appears on the sites of
 * `page_site`, with its order (`sort`) and menu flag (`in_menu`) per site: exactly one site in the `scoped` site mode, one or
 * more in the `shared` mode. Its language is one of each of its sites' languages, and its slug is unique among the pages of
 * that language on each of its sites.
 *
 * `blocks` is the state of the Filament Builder field: a list of `{type, data}` items with the types
 * `heading` (level, text), `text` (body) and `image` (image path on the cms-media disk, alt, caption); the block
 * catalogue (`App\Domain\Cms\Blocks\BlockCatalogue`) is the source of truth for them.
 *
 * A page is soft deleted, so its revisions stay; a deleted page is not exported. Content and sites are written through
 * `SavePageCommand`, which records a revision.
 *
 * @property int $id
 * @property string $locale
 * @property string $translation_key uuid
 * @property string $slug
 * @property string $title
 * @property string|null $description
 * @property bool $is_published
 * @property bool $noindex page stays out of the sitemap, llms.txt and the Markdown versions of the site
 * @property bool $offer_in_other_locales false: the other languages of its sites do not fall back to this page
 * @property string|null $og_image path on the cms-media disk; the site image is used when empty
 * @property array<array-key, mixed>|null $blocks
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Collection<int, PageRevision> $revisions
 * @property-read Collection<int, Site> $sites
 */
#[Fillable(['locale', 'translation_key', 'slug', 'title', 'description', 'is_published', 'noindex', 'offer_in_other_locales', 'og_image', 'blocks'])]
class Page extends Model
{
    use ReadsPlacement;
    use SoftDeletes;

    /** @return HasMany<PageRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(PageRevision::class)->latest('id');
    }

    /** @return BelongsToMany<Site, $this> */
    public function sites(): BelongsToMany
    {
        return $this->belongsToMany(Site::class)->withPivot(['sort', 'in_menu']);
    }

    /**
     * The ids of the sites the page is on, read from the database (not the loaded relation).
     *
     * @return list<int>
     */
    public function siteIds(): array
    {
        return array_values(array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $this->sites()->pluck('sites.id')->all()));
    }

    /** Whether the page is the home page of a language of a site. */
    public function isHomeOfASite(): bool
    {
        return $this->exists && SiteLocale::query()->where('home_page_id', $this->id)->exists();
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('is_published', true);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOnSite(Builder $query, int $siteId): Builder
    {
        return $query->whereHas('sites', static fn (Builder $sites): Builder => $sites->whereKey($siteId));
    }

    /**
     * Pages the site shows now or showed before: published ones and the ones that have an applied revision with
     * `is_published` (a page that was unpublished). A draft page that was never published is not among them.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeAffectingTheSite(Builder $query): Builder
    {
        return $query->where(static fn (Builder $pages): Builder => $pages
            ->where('is_published', true)
            ->orWhereExists(static fn (QueryBuilder $revisions): QueryBuilder => $revisions
                ->selectRaw('1')
                ->from('page_revisions')
                ->whereColumn('page_revisions.page_id', 'pages.id')
                ->where('page_revisions.status', RevisionStatus::Applied->value)
                ->where('page_revisions.is_published', true)));
    }

    protected static function booted(): void
    {
        // A page without translations has a key of its own.
        static::creating(static function (self $page): void {
            if (($page->getAttributes()['translation_key'] ?? null) === null) {
                $page->translation_key = (string) Str::uuid();
            }
        });

        // A page that is not published and was not before is not in the export: no change of its sites, no Publish badge.
        static::saved(static function (self $page): void {
            if ($page->is_published || ( ! $page->wasRecentlyCreated && $page->wasChanged('is_published'))) {
                ContentChanges::touch(...$page->siteIds());
            }
        });
        // Deleting or bringing back a page changes the export only when the page is published.
        static::deleted(static function (self $page): void {
            if ($page->is_published) {
                ContentChanges::touch(...$page->siteIds());
            }
        });
        static::restored(static function (self $page): void {
            if ($page->is_published) {
                ContentChanges::touch(...$page->siteIds());
            }
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_published' => 'boolean',
            'offer_in_other_locales' => 'boolean',
            'noindex' => 'boolean',
            'blocks' => 'array',
        ];
    }
}
