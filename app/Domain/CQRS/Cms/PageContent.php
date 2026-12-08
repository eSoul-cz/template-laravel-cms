<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Cms;

use App\Application\Cms\CmsSettings;
use App\Domain\Cms\Blocks\BlockValidator;
use App\Domain\Cms\ContentExport;
use App\Domain\Cms\ContentLocale;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\Message;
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

        if ( ! $exists && ! array_key_exists('title', $attributes)) {
            $problems[] = new Message('problems.page.titleRequired');
        }

        if ( ! $exists && ! array_key_exists('slug', $attributes)) {
            $problems[] = new Message('problems.page.slugRequired');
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
            $problems[] = new Message('problems.language.invalid');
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
            $problems = [...$problems, ...$this->optionalText($attributes['description'], PageLimits::DESCRIPTION, 'problems.page.descriptionMustBeText', 'problems.page.descriptionTooLong')];
        }

        if (array_key_exists('og_image', $attributes)) {
            $problems = [...$problems, ...$this->optionalText($attributes['og_image'], PageLimits::PATH, 'problems.page.ogImageMustBeText', 'problems.page.ogImageTooLong')];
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
     * @return array{0: array<int, Placement>, 1: list<Message>}
     */
    private function placements(mixed $sites): array
    {
        if ( ! is_array($sites)) {
            return [[], [new Message('problems.page.sitesNotList')]];
        }

        $placements = [];
        $problems = [];

        foreach ($sites as $item) {
            $siteId = is_array($item) && is_numeric($item['site_id'] ?? null) ? (int) $item['site_id'] : null;

            if ($siteId === null) {
                $problems[] = new Message('problems.page.siteMissing');

                continue;
            }

            if (array_key_exists($siteId, $placements)) {
                $problems[] = new Message('problems.page.siteTwice');

                continue;
            }

            $sort = filter_var($item['sort'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

            if ($sort === false) {
                $problems[] = new Message('problems.page.sortInvalid');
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
            $problems[] = new Message('problems.page.siteUnknown');
        }

        if (CmsSettings::siteMode() === SiteMode::Scoped && count($placements) !== 1) {
            $problems[] = new Message('problems.page.singleSite');
        }

        return [$placements, $problems];
    }

    /** @return list<Message> */
    private function title(mixed $title): array
    {
        if ( ! is_string($title) || trim($title) === '') {
            return [new Message('problems.page.titleRequired')];
        }

        return mb_strlen($title) > PageLimits::TITLE ? [new Message('problems.page.titleTooLong', ['max' => PageLimits::TITLE])] : [];
    }

    /**
     * The `shared` blocks must name shared blocks the page can show: a variant in the page's language, or in the default
     * language of each of its sites (the export's fallback), as `DeleteSharedBlockCommand` keeps it. The variants are read
     * with a shared lock, so a variant being deleted at the same time is waited for.
     *
     * @param  list<int>  $siteIds
     * @return list<Message>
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
                $problems[] = new Message('problems.page.sharedBlockMissing', ['key' => $key]);
            } elseif ($locale !== null && ! in_array($locale, $locales, true) && array_diff($defaults, $locales) !== []) {
                $problems[] = new Message('problems.page.sharedBlockNoVariant', ['key' => $key, 'locale' => $locale]);
            }
        }

        return $problems;
    }

    /**
     * @param  list<int>  $siteIds  the sites the page will be on
     * @return list<Message>
     */
    private function slug(mixed $slug, string $locale, ?int $ownId, array $siteIds): array
    {
        if ( ! is_string($slug) || $slug === '') {
            return [new Message('problems.page.slugRequired')];
        }

        if (mb_strlen($slug) > PageLimits::SLUG) {
            return [new Message('problems.page.slugTooLong', ['max' => PageLimits::SLUG])];
        }

        if (preg_match(ContentExport::SLUG_PATTERN, $slug) !== 1) {
            return [new Message('problems.page.slugShape')];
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

        return $taken ? [new Message('problems.page.slugTaken', ['slug' => $slug])] : [];
    }

    /**
     * @param  list<int>  $siteIds
     * @return list<Message>
     */
    private function localeOnSites(string $locale, array $siteIds): array
    {
        $missing = Site::query()
            ->whereKey($siteIds)
            ->whereDoesntHave('locales', static fn (Builder $locales): Builder => $locales->where('locale', $locale))
            ->orderBy('key')
            ->pluck('key');

        return $missing->isEmpty() ? [] : [new Message('problems.language.notOnSites', ['locale' => $locale, 'sites' => $missing->implode(', ')])];
    }

    /** @return list<Message> */
    private function translation(mixed $translationKey, string $locale, ?int $ownId): array
    {
        if ($translationKey === null) {
            return [];
        }

        if ( ! is_string($translationKey) || ! Str::isUuid($translationKey)) {
            return [new Message('problems.translationKey.invalid')];
        }

        $taken = Page::withTrashed()
            ->where('translation_key', $translationKey)
            ->where('locale', $locale)
            ->when($ownId !== null, static fn (Builder $pages): Builder => $pages->whereKeyNot($ownId))
            ->exists();

        return $taken ? [new Message('problems.page.translationTaken', ['locale' => $locale])] : [];
    }

    /**
     * @param  string  $textKey  the problem of a value that is not text
     * @param  string  $longKey  the problem of a text over the maximum length
     * @return list<Message>
     */
    private function optionalText(mixed $value, int $maxLength, string $textKey, string $longKey): array
    {
        if ($value === null) {
            return [];
        }

        if ( ! is_string($value)) {
            return [new Message($textKey)];
        }

        return mb_strlen($value) > $maxLength ? [new Message($longKey, ['max' => $maxLength])] : [];
    }
}
