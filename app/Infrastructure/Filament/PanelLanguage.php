<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament;

use App\Infrastructure\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\App;
use Livewire\Component;
use Locale;

/**
 * The language of the admin panel: the signed-in user's choice (`users.locale`) among the languages the project offers
 * (`config/admin.php`, `ADMIN_LOCALES`), else `APP_LOCALE`. Filament's own interface follows it from Filament's
 * translation files; it is independent of any content language the panel edits.
 */
final class PanelLanguage
{
    /**
     * @return list<string>
     */
    public static function offered(): array
    {
        $locales = config('admin.locales');

        return is_array($locales) ? array_values(array_filter($locales, is_string(...))) : [];
    }

    /**
     * The language the user chose, while the project still offers it.
     */
    public static function chosenBy(mixed $user): ?string
    {
        return $user instanceof User && in_array($user->locale, self::offered(), true) ? $user->locale : null;
    }

    /**
     * One user menu item per offered language, named in that language, except the one the panel runs in.
     *
     * @return list<Action>
     */
    public static function menuItems(): array
    {
        return array_map(static fn (string $locale): Action => Action::make('language_' . $locale)
            ->label(self::name($locale))
            ->icon(Heroicon::OutlinedLanguage)
            ->visible(static fn (): bool => App::getLocale() !== $locale)
            ->action(static function (Component $livewire) use ($locale): void {
                $user = Filament::auth()->user();
                if ( ! $user instanceof User) {
                    return;
                }

                $user->locale = $locale;
                $user->save();

                // A reload renders the page and Filament's own interface in the new language.
                $livewire->redirect(url()->previous(Filament::getUrl() ?? '/'));
            }), self::offered());
    }

    private static function name(string $locale): string
    {
        return mb_ucfirst(Locale::getDisplayName($locale, $locale) ?: $locale);
    }
}
