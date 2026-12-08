<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Translations;

use App\Infrastructure\Filament\CmsAdmin;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\SharedBlock;
use App\Infrastructure\Models\SiteLocale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The versions of a page or shared block in the languages of its sites in view (ADR-0012 Decision 5): the versions share a
 * translation key. A page's languages are those of its sites, a shared block's those of every site. Every site has its own
 * default language: a version is the source of a language when it is in the default language of a site that has that language
 * as another one. Versions of a page that the admin does not show (a page of another site in the `scoped` mode) are not seen.
 */
final readonly class Translations
{
    /**
     * @param  list<string>  $locales  every language of the sites, the first site's default first
     * @param  array<int, list<string>>  $siteLocales  the languages of each site, its default first
     * @param  Collection<string, Page|SharedBlock>  $versions  by language
     */
    private function __construct(public array $locales, private array $siteLocales, private Collection $versions) {}

    public static function of(Page|SharedBlock $record): self
    {
        $inView = CmsAdmin::sites()->modelKeys();
        $siteIds = $record instanceof Page ? array_values(array_intersect($record->siteIds(), $inView)) : $inView;
        $siteLocales = SiteLocale::query()->whereIn('site_id', $siteIds)->orderBy('position')->orderBy('site_id')->get();

        return self::from($record, $siteLocales, self::versionsOf($record));
    }

    /**
     * Restricts pages to the site in view, as PageResource does for the records it opens.
     *
     * @param  Builder<Page>  $pages
     * @return Builder<Page>
     */
    public static function visiblePages(Builder $pages): Builder
    {
        $site = self::soleSiteInView();

        return $site === null ? $pages : $pages->whereHas('sites', static fn (Builder $onSite): Builder => $onSite->whereKey($site));
    }

    /** The one site the admin shows (the tenant, or the only site), whose pages alone are visible; null when it shows several. */
    public static function soleSiteInView(): ?int
    {
        $sites = CmsAdmin::sites();

        return $sites->count() === 1 ? $sites->firstOrFail()->id : null;
    }

    /**
     * @param  Collection<int, SiteLocale>  $siteLocales  the languages of the sites of the record, by position then site
     * @param  Collection<int, Page|SharedBlock>  $versions  every version of the record's translation key
     */
    public static function from(Page|SharedBlock $record, Collection $siteLocales, Collection $versions): self
    {
        $locales = [];
        $bySite = [];

        foreach ($siteLocales->sortBy([['position', 'asc'], ['site_id', 'asc']]) as $row) {
            $locales[] = $row->locale;
            $bySite[$row->site_id][] = $row->locale;
        }

        /** @var Collection<string, Page|SharedBlock> $byLocale */
        $byLocale = $versions->keyBy(static fn (Page|SharedBlock $version): string => $version->locale);

        return new self(array_values(array_unique([...$locales, $record->locale])), $bySite, $byLocale);
    }

    /** Whether the language is the default of one of the sites. */
    public function isDefault(string $locale): bool
    {
        foreach ($this->siteLocales as $locales) {
            if ($locales[0] === $locale) {
                return true;
            }
        }

        return false;
    }

    public function in(string $locale): Page|SharedBlock|null
    {
        return $this->versions->get($locale);
    }

    /** The version that `$locale` translates: the default language's version of a site that has `$locale` as another language. */
    public function sourceOf(string $locale): Page|SharedBlock|null
    {
        foreach ($this->siteLocales as $locales) {
            $source = $locales[0] !== $locale && in_array($locale, $locales, true) ? $this->versions->get($locales[0]) : null;

            if ($source !== null && ! $source->trashed()) {
                return $source;
            }
        }

        return null;
    }

    /** Whether the record translates a source in the default language of one of its sites. */
    public function translates(Page|SharedBlock $record): bool
    {
        return $this->sourceOf($record->locale) !== null;
    }

    public function state(string $locale): TranslationState
    {
        $version = $this->in($locale);
        $source = $this->sourceOf($locale);

        if ($version !== null) {
            if ($version->trashed()) {
                return TranslationState::Deleted;
            }

            // The site falls back to the default language while a translation is not published.
            if ($version instanceof Page && ! $version->is_published && $this->isSecondary($locale)) {
                return TranslationState::Draft;
            }

            $outdated = $source?->updated_at !== null && $version->updated_at !== null && $source->updated_at->greaterThan($version->updated_at);

            return $outdated ? TranslationState::Outdated : TranslationState::Translated;
        }

        if ($source === null) {
            return TranslationState::Missing;
        }

        // A shared block always falls back; a page only when it is offered in the other languages.
        return $source instanceof Page && ! $source->offer_in_other_locales ? TranslationState::NotOffered : TranslationState::FallsBack;
    }

    /** @return array<string, TranslationState> by language, the first site's default first */
    public function states(): array
    {
        $states = [];

        foreach ($this->locales as $locale) {
            $states[$locale] = $this->state($locale);
        }

        return $states;
    }

    /**
     * The versions of the record that the admin shows: a deleted shared block variant is restored by saving it again (so it
     * does not count), a deleted page's version still holds its language; pages are those of the site in view.
     *
     * @return Collection<int, Page|SharedBlock>
     */
    private static function versionsOf(Page|SharedBlock $record): Collection
    {
        /** @var list<Page|SharedBlock> $versions */
        $versions = $record instanceof SharedBlock
            ? SharedBlock::query()->where('translation_key', $record->translation_key)->get()->all()
            : self::visiblePages(Page::withTrashed()->where('translation_key', $record->translation_key))->get()->all();

        return new Collection($versions);
    }

    /** Whether a site has the language as another than its default. */
    private function isSecondary(string $locale): bool
    {
        foreach ($this->siteLocales as $locales) {
            if ($locales[0] !== $locale && in_array($locale, $locales, true)) {
                return true;
            }
        }

        return false;
    }
}
