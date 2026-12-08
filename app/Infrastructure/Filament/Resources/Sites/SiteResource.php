<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Resources\Sites;

use App\Domain\Cms\ContentLocale;
use App\Domain\Cms\SiteKey;
use App\Domain\Cms\SiteVariable;
use App\Infrastructure\Cms\FormOrigins;
use App\Infrastructure\Filament\CmsAdmin;
use App\Infrastructure\Filament\Resources\Sites\Pages\CreateSite;
use App\Infrastructure\Filament\Resources\Sites\Pages\EditSite;
use App\Infrastructure\Filament\Resources\Sites\Pages\ListSites;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\SiteLocale;
use BackedEnum;
use Closure;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The sites of the CMS, for administrators: key, name, URL and origins, the languages with their home pages, and the members
 * who edit the site in the `scoped` site mode. Not scoped to the tenant: an administrator sees every site.
 */
final class SiteResource extends Resource
{
    protected static ?string $model = Site::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static ?int $navigationSort = 60;

    public static function getModelLabel(): string
    {
        return langText('admin.sites.modelLabel');
    }

    public static function getPluralModelLabel(): string
    {
        return langText('admin.sites.pluralModelLabel');
    }

    /** The label in Filament's own phrases ("Create :label", the record title): the form a sentence takes after a verb. */
    public static function getTitleCaseModelLabel(): string
    {
        return langText('admin.sites.labelInAction');
    }

    /** The heading of the list and the breadcrumb. */
    public static function getTitleCasePluralModelLabel(): string
    {
        return langText('admin.sites.heading');
    }

    public static function getNavigationLabel(): string
    {
        return langText('admin.sites.navigationLabel');
    }

    public static function canAccess(): bool
    {
        return CmsAdmin::isAdministrator();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(langText('admin.sites.section.site'))->columns(2)->schema([
                TextInput::make('key')
                    ->label(langText('admin.sites.field.key'))
                    ->required()
                    ->maxLength(SiteKey::MAX_LENGTH)
                    ->regex(SiteKey::PATTERN)
                    ->unique(ignoreRecord: true)
                    ->disabledOn('edit')
                    ->helperText(static fn (?Site $record): string => $record === null
                        ? langText('admin.sites.hint.keyCreate')
                        : langText('admin.sites.hint.keyEdit', format: [
                            'variables' => implode(', ', array_map(static fn (SiteVariable $variable): string => $variable->envName($record->key), SiteVariable::cases())),
                        ])),
                TextInput::make('name')->label(langText('admin.sites.field.name'))->required()->maxLength(255),
                TextInput::make('url')
                    ->label(langText('admin.sites.field.url'))
                    ->required()
                    ->url()
                    ->maxLength(255)
                    ->rule(static fn (?Site $record): Closure => self::originsOfNoOtherSite($record))
                    ->helperText(langText('admin.sites.hint.url')),
                TagsInput::make('extra_origins')
                    ->label(langText('admin.sites.field.extraOrigins'))
                    ->placeholder('https://www.example.com')
                    ->rule(static fn (?Site $record): Closure => self::originsOfNoOtherSite($record))
                    ->helperText(langText('admin.sites.hint.extraOrigins')),
            ]),
            Section::make(langText('admin.sites.section.languages'))
                ->description(langText('admin.sites.section.languagesDescription'))
                ->schema([
                    Repeater::make('locales')
                        ->label(langText('admin.sites.field.locales'))
                        ->hiddenLabel()
                        ->schema([
                            TextInput::make('locale')
                                ->label(langText('admin.sites.field.locale'))
                                ->required()
                                ->maxLength(12)
                                ->regex(ContentLocale::PATTERN)
                                ->helperText(langText('admin.sites.hint.locale')),
                            Select::make('home_page_id')
                                ->label(langText('admin.sites.field.homePage'))
                                ->options(static fn (?Site $record, Get $get): array => self::homePageOptions($record, $get('locale')))
                                ->searchable(),
                        ])
                        ->columns(2)
                        ->reorderable()
                        ->minItems(1)
                        ->defaultItems(1),
                ]),
            Section::make(langText('admin.sites.section.members'))
                ->description(langText('admin.sites.section.membersDescription'))
                ->schema([
                    Select::make('users')->label(langText('admin.sites.field.users'))->hiddenLabel()->relationship('users', 'name')->multiple()->preload()->searchable(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(langText('admin.sites.field.name'))->searchable()->sortable(),
                TextColumn::make('key')->label(langText('admin.sites.field.key'))->searchable(),
                TextColumn::make('url')->label(langText('admin.sites.field.url')),
                TextColumn::make('languages')
                    ->label(langText('admin.sites.column.languages'))
                    ->state(static fn (Site $record): string => $record->locales->map(static fn (SiteLocale $locale): string => $locale->locale)->implode(', ')),
            ])
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with('locales'))
            ->defaultSort('name')
            ->recordActions([EditAction::make()]);
    }

    /**
     * The pages of a language on the site, the candidates for its home page.
     *
     * @return array<int, string> id => title
     */
    public static function homePageOptions(?Site $site, mixed $locale): array
    {
        $options = [];

        if ($site === null || ! is_string($locale)) {
            return $options;
        }

        foreach ($site->pages()->where('locale', ContentLocale::normalise($locale))->orderBy('title')->get() as $page) {
            $options[$page->id] = $page->title;
        }

        return $options;
    }

    /**
     * The form's `locales` of a site, in order.
     *
     * @return list<array{locale: string, home_page_id: int|null}>
     */
    public static function localesOf(Site $site): array
    {
        return array_values($site->locales()->get()->map(static fn (SiteLocale $locale): array => ['locale' => $locale->locale, 'home_page_id' => $locale->home_page_id])->all());
    }

    /**
     * The `locales` of the form as the command takes them.
     *
     * @return list<array{locale: string, home_page_id: int|null}>
     */
    public static function localesFromForm(mixed $locales): array
    {
        $items = [];

        foreach (is_array($locales) ? $locales : [] as $item) {
            if (is_array($item) && is_string($item['locale'] ?? null)) {
                $home = $item['home_page_id'] ?? null;
                $items[] = ['locale' => $item['locale'], 'home_page_id' => is_numeric($home) && Page::query()->whereKey((int) $home)->exists() ? (int) $home : null];
            }
        }

        return $items;
    }

    /** @return array<string, PageRegistration> */
    public static function getPages(): array
    {
        return [
            'index' => ListSites::route('/'),
            'create' => CreateSite::route('/create'),
            'edit' => EditSite::route('/{record}/edit'),
        ];
    }

    /**
     * A validation rule: the origin (or each one of a list) belongs to no other site, so a form post says its site.
     *
     * @return Closure(string, mixed, Closure(string): mixed): void
     */
    private static function originsOfNoOtherSite(?Site $record): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($record): void {
            $origins = resolve(FormOrigins::class);

            foreach (is_array($value) ? $value : [$value] as $origin) {
                if ( ! is_string($origin)) {
                    continue;
                }

                $other = $origins->claimedBy($origin, $record?->id);

                if ($other !== null) {
                    $fail(langText('admin.sites.problem.originTaken', format: ['origin' => $origin, 'site' => $other->name]));
                }
            }
        };
    }
}
