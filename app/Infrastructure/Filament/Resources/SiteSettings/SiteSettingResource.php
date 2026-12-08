<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Resources\SiteSettings;

use App\Application\Contract\Cms\PublicMediaStore;
use App\Infrastructure\Filament\CmsAdmin;
use App\Infrastructure\Filament\Resources\SiteSettings\Pages\EditSiteSetting;
use App\Infrastructure\Filament\Resources\SiteSettings\Pages\ListSiteSettings;
use App\Infrastructure\Filament\Translations\TranslationSwitcher;
use App\Infrastructure\Models\SiteLocale;
use App\Infrastructure\Models\SiteSetting;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The settings of each site. The record is the row of the site's default language; with several languages the form has one
 * tab per language (ADR-0012 Decision 5), whose rows it saves too: an empty field of another language falls back to the
 * default language's value, shown as its placeholder. In the `shared` site mode administrators edit the settings of every
 * site; in the `scoped` mode the members of a site edit its settings. With one site the list opens its settings directly.
 */
final class SiteSettingResource extends Resource
{
    /** The fields a language other than the default has. */
    public const array TRANSLATED = ['site_name', 'description', 'contact_email', 'footer_text', 'og_image'];

    protected static ?string $model = SiteSetting::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 20;

    public static function getModelLabel(): string
    {
        return langText('admin.siteSettings.modelLabel');
    }

    public static function getPluralModelLabel(): string
    {
        return langText('admin.siteSettings.pluralModelLabel');
    }

    /** The label in Filament's own phrases ("Create :label", the record title): the form a sentence takes after a verb. */
    public static function getTitleCaseModelLabel(): string
    {
        return langText('admin.siteSettings.labelInAction');
    }

    /** The heading of the list and the breadcrumb. */
    public static function getTitleCasePluralModelLabel(): string
    {
        return langText('admin.siteSettings.heading');
    }

    public static function getNavigationLabel(): string
    {
        return langText('admin.siteSettings.navigationLabel');
    }

    public static function canAccess(): bool
    {
        return CmsAdmin::isScoped() || CmsAdmin::isAdministrator();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components(static function (?SiteSetting $record): array {
            $others = self::otherLocales($record);

            if ($record === null || $others === []) {
                return self::fields(null, $record);
            }

            $tabs = [Tab::make(langText('admin.siteSettings.tab.defaultLanguage', format: ['language' => TranslationSwitcher::languageName($record->locale)]))->columns(2)->schema(self::fields(null, $record))];

            foreach ($others as $locale) {
                $tabs[] = Tab::make(TranslationSwitcher::languageName($locale))
                    ->columns(2)
                    ->statePath("locales.{$locale}")
                    ->schema(self::fields($locale, $record));
            }

            return [Tabs::make(langText('admin.siteSettings.tab.languages'))->columnSpanFull()->tabs($tabs)];
        });
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('site.name')->label(langText('admin.siteSettings.column.site'))->sortable(),
                TextColumn::make('languages')
                    ->label(langText('admin.siteSettings.column.languages'))
                    ->state(static fn (SiteSetting $record): array => $record->site->locales()->orderBy('position')->pluck('locale')->all())
                    ->badge()
                    ->visible(static fn (): bool => CmsAdmin::isMultilingual()),
                TextColumn::make('site_name')->label(langText('admin.siteSettings.column.siteName')),
            ])
            ->recordActions([EditAction::make()]);
    }

    /** @return Builder<SiteSetting> */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<SiteSetting> $query */
        $query = parent::getEloquentQuery();

        // One row per site: its default language's, which the form edits with the other languages.
        return CmsAdmin::scopeBySiteId($query)
            ->whereExists(SiteLocale::query()
                ->whereColumn('site_locales.site_id', 'site_settings.site_id')
                ->whereColumn('site_locales.locale', 'site_settings.locale')
                ->where('position', 0)
                ->getQuery())
            ->orderBy('site_id')
            ->with('site');
    }

    /**
     * The languages of the record's site after the default one, in their order.
     *
     * @return list<string>
     */
    public static function otherLocales(?SiteSetting $record): array
    {
        if ($record === null) {
            return [];
        }

        return array_values(array_filter(
            $record->site->locales()->where('position', '>', 0)->orderBy('position')->pluck('locale')->all(),
            is_string(...),
        ));
    }

    /** @return array<string, PageRegistration> */
    public static function getPages(): array
    {
        return [
            'index' => ListSiteSettings::route('/'),
            'edit' => EditSiteSetting::route('/{record}/edit'),
        ];
    }

    /**
     * The fields of the default language (`$locale` null) or of another language, whose empty fields show the default's
     * value as their placeholder.
     *
     * @return list<Field>
     */
    private static function fields(?string $locale, ?SiteSetting $default): array
    {
        $placeholder = static function (string $field) use ($locale, $default): ?string {
            $value = $locale === null ? null : $default?->getAttribute($field);

            return is_string($value) && $value !== '' ? $value : null;
        };

        return array_values(array_filter([
            TextInput::make('site_name')
                ->label(langText('admin.siteSettings.field.siteName'))
                ->required($locale === null)
                ->maxLength(255)
                ->placeholder($placeholder('site_name'))
                // The column is not nullable: an empty name of another language falls back to the default one.
                ->dehydrateStateUsing(static fn (?string $state): string => $state ?? ''),
            Textarea::make('description')->label(langText('admin.siteSettings.field.description'))->rows(2)->maxLength(300)->helperText(langText('admin.siteSettings.hint.description'))
                ->placeholder($placeholder('description')),
            TextInput::make('contact_email')->label(langText('admin.siteSettings.field.contactEmail'))->email()->maxLength(255)
                ->placeholder($placeholder('contact_email')),
            $locale === null
                ? Textarea::make('form_recipients')
                    ->label(langText('admin.siteSettings.field.formRecipients'))
                    ->rows(2)
                    ->maxLength(1000)
                    ->helperText(langText('admin.siteSettings.hint.formRecipients'))
                : null,
            Textarea::make('footer_text')->label(langText('admin.siteSettings.field.footerText'))->rows(2)->maxLength(500)
                ->placeholder($placeholder('footer_text')),
            FileUpload::make('og_image')
                ->label(langText('admin.siteSettings.field.ogImage'))
                ->helperText($locale === null ? langText('admin.siteSettings.hint.ogImage') : langText('admin.siteSettings.hint.ogImageFallback'))
                ->disk(PublicMediaStore::MEDIA_DISK)
                ->directory('images')
                ->visibility('public')
                ->image()
                ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp', 'image/avif'])
                ->maxSize(10240),
        ]));
    }
}
