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

    public static function canAccess(): bool
    {
        return CmsAdmin::isAdministrator();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Site')->columns(2)->schema([
                TextInput::make('key')
                    ->required()
                    ->maxLength(SiteKey::MAX_LENGTH)
                    ->regex(SiteKey::PATTERN)
                    ->unique(ignoreRecord: true)
                    ->disabledOn('edit')
                    ->helperText(static fn (?Site $record): string => $record === null
                        ? 'a-z, 0-9 and single hyphens. Used in the environment variables CMS_SITE_<KEY>_* and the publisher\'s alias; it cannot change later.'
                        : 'Environment: ' . implode(', ', array_map(static fn (SiteVariable $variable): string => $variable->envName($record->key), SiteVariable::cases())) . '.'),
                TextInput::make('name')->required()->maxLength(255),
                TextInput::make('url')
                    ->label('URL')
                    ->required()
                    ->url()
                    ->maxLength(255)
                    ->rule(static fn (?Site $record): Closure => self::originsOfNoOtherSite($record))
                    ->helperText('The canonical origin, e.g. https://example.com: links, and the form endpoint accepts posts from it.'),
                TagsInput::make('extra_origins')
                    ->label('Other origins')
                    ->placeholder('https://www.example.com')
                    ->rule(static fn (?Site $record): Closure => self::originsOfNoOtherSite($record))
                    ->helperText('Further origins whose forms post to this CMS (www, an old domain).'),
            ]),
            Section::make('Languages')
                ->description('The first language is the default one, at the root of the site; the others live under /<code>/. Changing the default language changes the URLs: add redirects. Each language needs a dictionary in the frontend.')
                ->schema([
                    Repeater::make('locales')
                        ->hiddenLabel()
                        ->schema([
                            TextInput::make('locale')
                                ->label('Language')
                                ->required()
                                ->maxLength(12)
                                ->regex(ContentLocale::PATTERN)
                                ->helperText('cs, en, de-at'),
                            Select::make('home_page_id')
                                ->label('Home page')
                                ->options(static fn (?Site $record, Get $get): array => self::homePageOptions($record, $get('locale')))
                                ->searchable(),
                        ])
                        ->columns(2)
                        ->reorderable()
                        ->minItems(1)
                        ->defaultItems(1),
                ]),
            Section::make('Members')
                ->description('In the scoped site mode, members edit this site; administrators edit every site.')
                ->schema([
                    Select::make('users')->hiddenLabel()->relationship('users', 'name')->multiple()->preload()->searchable(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('key')->searchable(),
                TextColumn::make('url')->label('URL'),
                TextColumn::make('languages')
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
                $other = is_string($origin) ? $origins->claimedBy($origin, $record?->id) : null;

                if ($other !== null) {
                    $fail("The origin {$origin} belongs to the site {$other->name}.");
                }
            }
        };
    }
}
