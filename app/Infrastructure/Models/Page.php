<?php

declare(strict_types=1);

namespace App\Infrastructure\Models;

use App\Application\Cms\ContentChanges;
use App\Domain\Cms\RevisionStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;

/**
 * A page of the static site. The home page is rendered at `/`, the others at `/<slug>/`.
 *
 * `blocks` is the state of the Filament Builder field: a list of `{type, data}` items with the types
 * `heading` (level, text), `text` (body) and `image` (image path on the cms-media disk, alt, caption); the block
 * catalogue (`App\Domain\Cms\Blocks\BlockCatalogue`) is the source of truth for them.
 *
 * A page is soft deleted, so its revisions stay; a deleted page is not exported. Content is written through
 * `SavePageCommand`, which records a revision.
 *
 * @property int $id
 * @property string $slug
 * @property string $title
 * @property string|null $description
 * @property bool $is_home
 * @property bool $is_published
 * @property int $sort
 * @property bool $noindex page stays out of the sitemap, llms.txt and the Markdown versions of the site
 * @property string|null $og_image path on the cms-media disk; the site image is used when empty
 * @property array<array-key, mixed>|null $blocks
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Collection<int, PageRevision> $revisions
 */
#[Fillable(['slug', 'title', 'description', 'is_home', 'is_published', 'sort', 'noindex', 'og_image', 'blocks'])]
class Page extends Model
{
    use SoftDeletes;

    /** @return HasMany<PageRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(PageRevision::class)->latest('id');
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
        // One home page: marking this one unsets the others (query update, no events).
        static::saved(static function (self $page): void {
            if ($page->is_home) {
                $others = self::query()->whereKeyNot($page->getKey())->where('is_home', true);
                // A draft that takes the home flag from a published page changes the export, whatever the draft is.
                $displacesPublished = (clone $others)->where('is_published', true)->exists();
                $others->update(['is_home' => false]);

                if ($displacesPublished) {
                    ContentChanges::touch();
                }
            }

            // A page that is not published and was not before is not in the export: no change of the site, no Publish badge.
            if ($page->is_published || ( ! $page->wasRecentlyCreated && $page->wasChanged('is_published'))) {
                ContentChanges::touch();
            }
        });
        // Deleting or bringing back a page changes the export only when the page is published.
        static::deleted(static function (self $page): void {
            if ($page->is_published) {
                ContentChanges::touch();
            }
        });
        static::restored(static function (self $page): void {
            if ($page->is_published) {
                ContentChanges::touch();
            }
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_home' => 'boolean',
            'is_published' => 'boolean',
            'sort' => 'integer',
            'noindex' => 'boolean',
            'blocks' => 'array',
        ];
    }
}
