<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Cms;

use App\Application\Cms\CmsSettings;
use App\Application\Cms\ContentChanges;
use App\Application\Dto\Cms\SavedPage;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\RevisionSource;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\SiteLocale;
use App\Infrastructure\Models\User;

/**
 * The one place that writes to the `pages` table and to the sites of a page: checks the content, fills the page, places it
 * on its sites and records the revision. The commands that reach it are the admin's and the system's (SavePage,
 * RestorePageRevision) and the acceptance of a proposal by a person (ApprovePageRevision); an assistant never gets here, it
 * creates draft pages and proposes revisions. Call it inside a transaction with the page locked.
 */
final readonly class PageWriter
{
    public function __construct(
        private PageContent $content,
        private PageRevisions $revisions,
    ) {}

    /**
     * Creates (`$page` null) or updates a page and records an applied revision. `sites` (a list of `{site_id, sort?,
     * in_menu?, is_home?}`) replaces the sites of the page; `is_home` makes it the home page of its language on that site. A
     * new page without `sites` goes on the only site when there is exactly one, and without `locale` it is in the default
     * language of its first site (CMS_CONTENT_LOCALE without a site). A save that changes nothing records no revision (the
     * `SavedPage` has none), and neither does a change of the sites alone, which is not part of the page's content.
     *
     * @param  array<string, mixed>  $attributes  fillable attributes of the page and `sites`; a missing key is left alone
     *
     * @throws InvalidPageContent
     */
    public function save(?Page $page, array $attributes, RevisionSource $source, ?User $author, ?string $assistant = null): SavedPage
    {
        $page ??= new Page();

        if ( ! $page->exists && ! array_key_exists('sites', $attributes)) {
            $only = Site::query()->limit(2)->pluck('id');
            $attributes['sites'] = $only->count() === 1 ? [['site_id' => $only->first()]] : [];
        }

        if ( ! $page->exists && ! array_key_exists('locale', $attributes)) {
            $attributes['locale'] = $this->defaultLocale($attributes['sites']);
        }

        $attributes = $this->content->check($attributes, $page);
        $previousLocale = $page->exists ? $page->locale : null;
        // A new page is always written.
        $written = $this->fill($page, $attributes);
        /** @var array<int, Placement>|null $placements */
        $placements = $attributes['sites'] ?? null;

        // A page in another language is no longer the home page of its former language.
        if ($previousLocale !== null && $previousLocale !== $page->locale) {
            SiteLocale::query()->where('home_page_id', $page->id)->where('locale', '!=', $page->locale)->update(['home_page_id' => null]);
        }

        if (is_array($placements)) {
            $this->place($page, $placements);
        }

        return new SavedPage($page->id, $written ? $this->revisions->record($page, $source, $author, $assistant)->id : null);
    }

    /**
     * Fills and saves the page when something changes; true when the page was written. The page is refreshed, so
     * that a new model has the column defaults that a revision snapshot reads.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws InvalidPageContent
     */
    public function apply(Page $page, array $attributes): bool
    {
        return $this->fill($page, $this->content->check($attributes, $page));
    }

    /** @param  array<string, mixed>  $attributes  checked attributes */
    private function fill(Page $page, array $attributes): bool
    {
        $page->fill(array_intersect_key($attributes, array_flip($page->getFillable())));

        if ($page->exists && ! $page->isDirty()) {
            return false;
        }

        $page->save();
        $page->refresh();

        return true;
    }

    /** The default language of the first site of raw placements; CMS_CONTENT_LOCALE without one. */
    private function defaultLocale(mixed $placements): string
    {
        $first = is_array($placements) ? reset($placements) : null;
        $siteId = is_array($first) && is_numeric($first['site_id'] ?? null) ? (int) $first['site_id'] : null;
        $locale = $siteId === null ? null : SiteLocale::query()->where('site_id', $siteId)->where('position', 0)->value('locale');

        return is_string($locale) ? $locale : CmsSettings::contentLocale();
    }

    /**
     * Puts the page on exactly these sites, with its order, menu flag and home flag on each. The sites before and after a
     * change are touched when the page is published: their exports changed.
     *
     * @param  array<int, Placement>  $placements  by site id
     */
    private function place(Page $page, array $placements): void
    {
        $before = $page->siteIds();
        $changes = $page->sites()->sync(array_map(
            static fn (Placement $placement): array => ['sort' => $placement->sort, 'in_menu' => $placement->inMenu],
            $placements,
        ));

        // The home page is a property of a site's language; a page that leaves a site stops being its home there.
        foreach (SiteLocale::query()->whereIn('site_id', [...$before, ...array_keys($placements)])->get() as $siteLocale) {
            $home = $siteLocale->locale === $page->locale && ($placements[$siteLocale->site_id] ?? null)?->isHome === true;

            if ($home && $siteLocale->home_page_id !== $page->id) {
                $siteLocale->update(['home_page_id' => $page->id]);
            } elseif ( ! $home && $siteLocale->home_page_id === $page->id) {
                $siteLocale->update(['home_page_id' => null]);
            }
        }

        if ($page->is_published && ($changes['attached'] !== [] || $changes['detached'] !== [] || $changes['updated'] !== [])) {
            ContentChanges::touch(...$before, ...array_keys($placements));
        }
    }
}
