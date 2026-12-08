<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Cms;

use App\Application\Cms\CmsSettings;
use App\Domain\Cms\Blocks\BlockValidator;
use App\Domain\Cms\ContentExport;
use App\Domain\Cms\ContentLocale;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\PageLimits;
use App\Domain\Cms\SiteMode;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\SharedBlock;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\SiteLocale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * Checks the content a command is about to write to a page, whoever the caller is: the maximum lengths, the language (a
 * language of each of the page's sites, and at most one page per translation key and language), the slug (its shape and
 * that no other page of the same language on the same site, deleted ones included, has it), the blocks against the block
 * catalogue and the sites of the page (`sites`: existing sites, each once; exactly one in the `scoped` site mode). Only the
 * attributes that are present are checked; a new page needs a title, a slug and a language.
 */
final readonly class PageContent
{
    public function __construct(private BlockValidator $blocks) {}

    /**
     * @param  array<string, mixed>  $attributes  `sites` is a list of placements `{site_id, sort?, in_menu?, is_home?}`
     * @return array<string, mixed> the attributes, with `blocks` as a plain list and `sites` as `array<site id, Placement>`
     *
     * @throws InvalidPageContent
     */
    public function check(array $attributes, ?Page $page): array
    {
        $exists = $page?->exists === true;
        $problems = [];

        foreach (['title', 'slug'] as $required) {
            if ( ! $exists && ! array_key_exists($required, $attributes)) {
                $problems[] = "The {$required} is required.";
            }
        }

        if (array_key_exists('title', $attributes)) {
            $problems = [...$problems, ...$this->title($attributes['title'])];
        }

        $placements = null;

        if (array_key_exists('sites', $attributes)) {
            [$placements, $siteProblems] = $this->placements($attributes['sites']);
            $attributes['sites'] = $placements;
            $problems = [...$problems, ...$siteProblems];
        }

        $siteIds = $placements !== null ? array_keys($placements) : ($exists ? $page->siteIds() : []);
        $locale = $attributes['locale'] ?? $page?->getAttribute('locale');

        if ( ! is_string($locale) || ! ContentLocale::isValid($locale)) {
            $problems[] = 'The language must be a language code (cs, en, de-at).';
            $locale = null;
        }

        // A published page (a restored revision too) must be in a language its sites still have.
        $publishing = ($attributes['is_published'] ?? false) === true;

        if ($locale !== null && (array_key_exists('locale', $attributes) || array_key_exists('sites', $attributes) || $publishing)) {
            $problems = [...$problems, ...$this->localeOnSites($locale, $siteIds)];
        }

        if ($locale !== null && (array_key_exists('locale', $attributes) || array_key_exists('translation_key', $attributes))) {
            $problems = [...$problems, ...$this->translation($attributes['translation_key'] ?? $page?->getAttribute('translation_key'), $locale, $exists ? $page->id : null)];
        }

        if ($locale !== null && (array_key_exists('slug', $attributes) || array_key_exists('sites', $attributes) || array_key_exists('locale', $attributes))) {
            $problems = [...$problems, ...$this->slug($attributes['slug'] ?? $page?->slug, $locale, $exists ? $page->id : null, $siteIds)];
        }

        if (array_key_exists('description', $attributes)) {
            $problems = [...$problems, ...$this->optionalText('description', $attributes['description'], PageLimits::DESCRIPTION)];
        }

        if (array_key_exists('og_image', $attributes)) {
            $problems = [...$problems, ...$this->optionalText('og_image', $attributes['og_image'], PageLimits::PATH)];
        }

        if (array_key_exists('blocks', $attributes)) {
            $problems = [...$problems, ...$this->blocks->validate($attributes['blocks'])];
            $problems = [...$problems, ...$this->sharedBlocks($attributes['blocks'], $locale, $siteIds)];

            // The Builder state is keyed by item uuids; a stored list is the plain shape.
            $attributes['blocks'] = is_array($attributes['blocks']) ? array_values($attributes['blocks']) : null;
        } elseif ($exists && $this->movesPage($page, $attributes, $siteIds)) {
            // The stored blocks stay, so the new language and sites must still show their shared blocks.
            $problems = [...$problems, ...$this->sharedBlocks($page->blocks, $locale, $siteIds)];
        }

        if ($problems !== []) {
            throw new InvalidPageContent($problems);
        }

        return $attributes;
    }

    /**
     * Whether the attributes put an existing page in another language or on other sites.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<int>  $siteIds  the sites the page will be on
     */
    private function movesPage(Page $page, array $attributes, array $siteIds): bool
    {
        if (array_key_exists('locale', $attributes) && $attributes['locale'] !== $page->locale) {
            return true;
        }

        if ( ! array_key_exists('sites', $attributes)) {
            return false;
        }

        $current = $page->siteIds();
        sort($current);
        sort($siteIds);

        return $current !== $siteIds;
    }

    /**
     * @return array{0: array<int, Placement>, 1: list<string>}
     */
    private function placements(mixed $sites): array
    {
        if ( ! is_array($sites)) {
            return [[], ['The sites must be a list.']];
        }

        $placements = [];
        $problems = [];

        foreach ($sites as $item) {
            $siteId = is_array($item) && is_numeric($item['site_id'] ?? null) ? (int) $item['site_id'] : null;

            if ($siteId === null) {
                $problems[] = 'Every site of the page needs its site.';

                continue;
            }

            if (array_key_exists($siteId, $placements)) {
                $problems[] = 'A page is on each site at most once.';

                continue;
            }

            $sort = filter_var($item['sort'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

            if ($sort === false) {
                $problems[] = 'The order of a page on a site is a whole number from 0.';
                $sort = 0;
            }

            $placements[$siteId] = new Placement(
                $sort,
                filter_var($item['in_menu'] ?? true, FILTER_VALIDATE_BOOL),
                filter_var($item['is_home'] ?? false, FILTER_VALIDATE_BOOL),
            );
        }

        $known = Site::query()->whereKey(array_keys($placements))->count();

        if ($known !== count($placements)) {
            $problems[] = 'A site of the page does not exist.';
        }

        if (CmsSettings::siteMode() === SiteMode::Scoped && count($placements) !== 1) {
            $problems[] = 'A page belongs to exactly one site.';
        }

        return [$placements, $problems];
    }

    /** @return list<string> */
    private function title(mixed $title): array
    {
        if ( ! is_string($title) || trim($title) === '') {
            return ['The title is required.'];
        }

        return mb_strlen($title) > PageLimits::TITLE ? ['The title must be at most ' . PageLimits::TITLE . ' characters.'] : [];
    }

    /**
     * The `shared` blocks must name shared blocks the page can show: a variant in the page's language, or in the default
     * language of each of its sites (the export's fallback), as `DeleteSharedBlockCommand` keeps it. The variants are read
     * with a shared lock, so a variant being deleted at the same time is waited for.
     *
     * @param  list<int>  $siteIds
     * @return list<string>
     */
    private function sharedBlocks(mixed $blocks, ?string $locale, array $siteIds): array
    {
        $keys = SharedBlock::keysIn(is_array($blocks) ? $blocks : null);

        if ($keys === []) {
            return [];
        }

        $variants = SharedBlock::query()->whereIn('translation_key', $keys)->sharedLock()->get(['translation_key', 'locale'])
            ->groupBy('translation_key')
            ->map(static fn (Collection $blocks): array => $blocks->map(static fn (SharedBlock $block): string => $block->locale)->all());
        $defaults = $siteIds === [] ? [] : SiteLocale::query()->whereIn('site_id', $siteIds)->where('position', 0)->get(['locale'])
            ->map(static fn (SiteLocale $default): string => $default->locale)->unique()->values()->all();
        $problems = [];

        foreach ($keys as $key) {
            $locales = $variants->get($key, []);

            if ($locales === []) {
                $problems[] = "The shared block {$key} does not exist.";
            } elseif ($locale !== null && ! in_array($locale, $locales, true) && array_diff($defaults, $locales) !== []) {
                $problems[] = "The shared block {$key} has no variant in {$locale} or in the default language of the page's sites.";
            }
        }

        return $problems;
    }

    /**
     * @param  list<int>  $siteIds  the sites the page will be on
     * @return list<string>
     */
    private function slug(mixed $slug, string $locale, ?int $ownId, array $siteIds): array
    {
        if ( ! is_string($slug) || $slug === '') {
            return ['The slug is required.'];
        }

        if (mb_strlen($slug) > PageLimits::SLUG) {
            return ['The slug must be at most ' . PageLimits::SLUG . ' characters.'];
        }

        if (preg_match(ContentExport::SLUG_PATTERN, $slug) !== 1) {
            return ['The slug may contain only a-z, 0-9 and single hyphens.'];
        }

        if ($siteIds === []) {
            return [];
        }

        $taken = Page::withTrashed()
            ->where('slug', $slug)
            ->where('locale', $locale)
            ->when($ownId !== null, static fn (Builder $pages): Builder => $pages->whereKeyNot($ownId))
            ->whereHas('sites', static fn (Builder $sites): Builder => $sites->whereKey($siteIds))
            ->exists();

        return $taken ? ["The slug \"{$slug}\" is used by another page in the same language on the same site."] : [];
    }

    /**
     * @param  list<int>  $siteIds
     * @return list<string>
     */
    private function localeOnSites(string $locale, array $siteIds): array
    {
        $missing = Site::query()
            ->whereKey($siteIds)
            ->whereDoesntHave('locales', static fn (Builder $locales): Builder => $locales->where('locale', $locale))
            ->orderBy('key')
            ->pluck('key');

        return $missing->isEmpty() ? [] : ["The language {$locale} is not a language of the site " . $missing->implode(', ') . '.'];
    }

    /** @return list<string> */
    private function translation(mixed $translationKey, string $locale, ?int $ownId): array
    {
        if ($translationKey === null) {
            return [];
        }

        if ( ! is_string($translationKey) || ! Str::isUuid($translationKey)) {
            return ['The translation key must be a UUID.'];
        }

        $taken = Page::withTrashed()
            ->where('translation_key', $translationKey)
            ->where('locale', $locale)
            ->when($ownId !== null, static fn (Builder $pages): Builder => $pages->whereKeyNot($ownId))
            ->exists();

        return $taken ? ["The page already has a translation in {$locale}."] : [];
    }

    /** @return list<string> */
    private function optionalText(string $name, mixed $value, int $maxLength): array
    {
        if ($value === null) {
            return [];
        }

        if ( ! is_string($value)) {
            return ["The {$name} must be text."];
        }

        return mb_strlen($value) > $maxLength ? ["The {$name} must be at most {$maxLength} characters."] : [];
    }
}
