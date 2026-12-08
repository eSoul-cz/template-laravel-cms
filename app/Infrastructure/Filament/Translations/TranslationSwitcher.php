<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Translations;

use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\PageLimits;
use App\Domain\Cms\RevisionSource;
use App\Domain\CQRS\Command\Cms\SavePageCommand;
use App\Infrastructure\Filament\CmsAdmin;
use App\Infrastructure\Filament\Resources\SharedBlocks\SharedBlockResource;
use App\Infrastructure\Localization\MessageText;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\SharedBlock;
use App\Infrastructure\Models\SiteLocale;
use App\Infrastructure\Models\User;
use Closure;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Component;
use Locale;

/**
 * The language switcher in the header of a page or shared block (ADR-0012 Decision 5): `Czech · English (falls back) ·
 * German (missing)`. A language with a version opens it; a language without one offers **Translate to …**, which creates
 * the version from the default language's one (blocks copied, title and slug suggested, not published) and opens it; for a
 * shared block it opens the create form filled with the default language's content, saving nothing yet.
 * Nothing appears while there is one language.
 */
final class TranslationSwitcher
{
    /**
     * @param  Closure(Page|SharedBlock): string  $editUrl
     * @return list<Action>
     */
    public static function actions(Page|SharedBlock $record, Closure $editUrl): array
    {
        if ( ! CmsAdmin::isMultilingual()) {
            return [];
        }

        $translations = Translations::of($record);
        $actions = [];

        foreach ($translations->states() as $locale => $state) {
            $name = 'language_' . str_replace('-', '_', $locale);
            $language = $translations->isDefault($locale)
                ? langText('admin.translations.switcher.defaultLanguage', format: ['language' => self::languageName($locale)])
                : self::languageName($locale);
            $version = $translations->in($locale);

            if ($locale === $record->locale) {
                $actions[] = Action::make($name)->label($language)->color('primary')->outlined()->disabled();
            } elseif ($version !== null) {
                $withState = match ($state) {
                    TranslationState::Outdated, TranslationState::Draft, TranslationState::Deleted => langText('admin.translations.switcher.withState', format: ['language' => $language, 'state' => $state->label()]),
                    default => $language,
                };
                $actions[] = Action::make($name)->label($withState)->color($state->color())->outlined()->url($editUrl($version));
            } else {
                $source = $translations->sourceOf($locale) ?? $record;
                $translate = Action::make($name)
                    ->label(langText('admin.translations.switcher.translateTo', format: ['language' => self::languageName($locale), 'state' => $state->label()]))
                    ->icon(Heroicon::OutlinedLanguage)
                    ->color('gray')
                    ->outlined();
                // A shared block has no published flag: its new variant would reach the export at once, so the editor gets the
                // create form filled with the source's content and nothing is saved until they save it.
                $actions[] = $source instanceof SharedBlock
                    ? $translate->url(SharedBlockResource::getUrl('create', ['translate' => $source->id, 'language' => $locale]))
                    : $translate->action(static function (Component $livewire) use ($source, $locale, $editUrl): void {
                        $translation = self::translate($source, $locale);

                        if ($translation !== null) {
                            $livewire->redirect($editUrl($translation));
                        }
                    });
            }
        }

        return $actions;
    }

    /** `cs` → Czech, `de-at` → German (Austria), in the language of the admin; the code itself without the intl extension. */
    public static function languageName(string $locale): string
    {
        $name = class_exists(Locale::class) ? Locale::getDisplayName(str_replace('-', '_', $locale), app()->getLocale()) : '';

        return is_string($name) && $name !== '' ? mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1) : $locale;
    }

    /** Creates the page in `$locale` from `$source`, unpublished; null (with a notification) when it is refused. */
    public static function translate(Page $source, string $locale): ?Page
    {
        $user = auth()->user();
        $author = $user instanceof User ? $user : null;

        try {
            $saved = CommandBus::dispatch(new SavePageCommand(null, self::pageTranslation($source, $locale), RevisionSource::Admin, $author));

            return Page::query()->findOrFail($saved->pageId);
        } catch (InvalidPageContent $invalid) {
            Notification::make()->danger()->title(langText('admin.translations.switcher.createFailed'))->body(MessageText::lines($invalid->problems))->persistent()->send();

            return null;
        }
    }

    /**
     * The page in `$locale` on those of the source's sites that have the language, in the same place, not published. Its slug
     * is the source's, unless a page of that language on those sites has it (see {@see self::freeSlug()}).
     *
     * @return array<string, mixed>
     */
    private static function pageTranslation(Page $source, string $locale): array
    {
        $placements = [];

        foreach ($source->sites()->get() as $site) {
            if (SiteLocale::query()->where('site_id', $site->id)->where('locale', $locale)->exists()) {
                $placements[] = ['site_id' => $site->id, 'sort' => $site->placementSort(), 'in_menu' => $site->placementInMenu(), 'is_home' => false];
            }
        }

        return [
            'title' => $source->title,
            'slug' => self::freeSlug($source->slug, $locale, array_column($placements, 'site_id')),
            'description' => $source->description,
            'noindex' => $source->noindex,
            'og_image' => $source->og_image,
            'blocks' => $source->blocks ?? [],
            'is_published' => false,
            'offer_in_other_locales' => $source->offer_in_other_locales,
            'locale' => $locale,
            'translation_key' => $source->translation_key,
            'sites' => $placements,
        ];
    }

    /**
     * `$slug`, else `$slug-$locale`, `$slug-$locale-2`, … : the first that no page of `$locale` on `$siteIds` has, deleted
     * pages included (the rule of PageContent's slug check).
     *
     * @param  list<int>  $siteIds
     */
    private static function freeSlug(string $slug, string $locale, array $siteIds): string
    {
        $taken = static fn (string $candidate): bool => $siteIds !== [] && Page::withTrashed()
            ->where('locale', $locale)
            ->where('slug', $candidate)
            ->whereHas('sites', static fn (Builder $sites): Builder => $sites->whereKey($siteIds))
            ->exists();

        if ( ! $taken($slug)) {
            return $slug;
        }

        for ($attempt = 1; ; $attempt++) {
            $suffix = "-{$locale}" . ($attempt > 1 ? "-{$attempt}" : '');
            $candidate = rtrim(mb_substr($slug, 0, PageLimits::SLUG - mb_strlen($suffix)), '-') . $suffix;

            if ( ! $taken($candidate)) {
                return $candidate;
            }
        }
    }
}
