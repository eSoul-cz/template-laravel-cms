<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Resources\Pages;

use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\Cms\ContentExport;
use App\Domain\Cms\PageLimits;
use App\Infrastructure\Filament\CmsAdmin;
use App\Infrastructure\Filament\Resources\Pages\Pages\CreatePage;
use App\Infrastructure\Filament\Resources\Pages\Pages\EditPage;
use App\Infrastructure\Filament\Resources\Pages\Pages\ListPages;
use App\Infrastructure\Filament\Resources\Pages\RelationManagers\RevisionsRelationManager;
use App\Infrastructure\Filament\Translations\SourcePanel;
use App\Infrastructure\Filament\Translations\TranslationColumn;
use App\Infrastructure\Filament\Translations\Translations;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\SiteLocale;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The pages. With one site in view (one site, or the current site of the `scoped` mode) the form edits the page's order,
 * menu flag and home flag on that site; in the `shared` mode with several sites it lists the sites the page appears on, each
 * with its own order, menu flag and home flag. The language fields appear once a second language exists.
 */
final class PageResource extends Resource
{
    protected static ?string $model = Page::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?int $navigationSort = 10;

    public static function getModelLabel(): string
    {
        return langText('admin.pages.modelLabel');
    }

    public static function getPluralModelLabel(): string
    {
        return langText('admin.pages.pluralModelLabel');
    }

    /** The label in Filament's own phrases ("Create :label", the record title): the form a sentence takes after a verb. */
    public static function getTitleCaseModelLabel(): string
    {
        return langText('admin.pages.labelInAction');
    }

    /** The heading of the list and the breadcrumb. */
    public static function getTitleCasePluralModelLabel(): string
    {
        return langText('admin.pages.heading');
    }

    public static function getNavigationLabel(): string
    {
        return langText('admin.pages.navigationLabel');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(langText('admin.pages.sections.page'))->columns(2)->schema([
                TextInput::make('title')
                    ->label(langText('admin.pages.fields.title'))
                    ->required()
                    ->maxLength(PageLimits::TITLE)
                    ->live(onBlur: true)
                    ->afterStateUpdated(static function (Set $set, ?string $state, ?string $old, ?Page $record): void {
                        // Suggest a slug for a new page only; the URL of an existing page must not change by accident.
                        if ($record === null && $state !== null) {
                            $set('slug', Str::slug($state));
                        }
                    }),
                TextInput::make('slug')
                    ->label(langText('admin.pages.fields.slug'))
                    ->required()
                    ->maxLength(PageLimits::SLUG)
                    ->regex(ContentExport::SLUG_PATTERN)
                    ->helperText(langText('admin.pages.fields.slugHelp')),
                Textarea::make('description')
                    ->label(langText('admin.pages.fields.description'))
                    ->rows(2)
                    ->maxLength(PageLimits::DESCRIPTION)
                    ->helperText(langText('admin.pages.fields.descriptionHelp'))
                    ->columnSpanFull(),
                Select::make('locale')
                    ->label(langText('admin.pages.fields.language'))
                    ->options(static fn (): array => self::languageOptions())
                    ->default(static fn (): ?string => array_key_first(self::languageOptions()))
                    ->required()
                    ->disabledOn('edit')
                    ->visible(static fn (): bool => CmsAdmin::isMultilingual()),
                Toggle::make('is_published')->label(langText('admin.pages.fields.published'))->default(true),
                Toggle::make('noindex')
                    ->label(langText('admin.pages.fields.noindex'))
                    ->helperText(langText('admin.pages.fields.noindexHelp')),
                Toggle::make('offer_in_other_locales')
                    ->label(langText('admin.pages.fields.offerInOtherLocales'))
                    ->default(true)
                    ->helperText(langText('admin.pages.fields.offerInOtherLocalesHelp'))
                    ->visible(static fn (): bool => CmsAdmin::isMultilingual()),
                FileUpload::make('og_image')
                    ->label(langText('admin.pages.fields.socialImage'))
                    ->helperText(langText('admin.pages.fields.socialImageHelp'))
                    ->disk(PublicMediaStore::MEDIA_DISK)
                    ->directory('images')
                    ->visibility('public')
                    ->image()
                    ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp', 'image/avif'])
                    ->maxSize(10240)
                    ->columnSpanFull(),
            ]),
            Section::make(langText('admin.pages.sections.onSite'))
                ->columns(3)
                ->statePath('placement')
                ->visible(static fn (): bool => CmsAdmin::sites()->count() === 1)
                ->schema(self::placementFields()),
            Section::make(langText('admin.pages.fields.sites'))
                ->description(langText('admin.pages.sections.sitesDescription'))
                ->visible(static fn (): bool => CmsAdmin::sites()->count() > 1)
                ->schema([
                    Repeater::make('sites')
                        ->label(langText('admin.pages.fields.sites'))
                        ->hiddenLabel()
                        ->schema([
                            Select::make('site_id')
                                ->label(langText('admin.pages.fields.site'))
                                ->options(static fn (): array => CmsAdmin::siteOptions())
                                ->required()
                                ->distinct(),
                            ...self::placementFields(),
                        ])
                        ->columns(4)
                        ->defaultItems(0),
                ]),
            Section::make(langText('admin.pages.sections.content'))->schema([
                PageBlocks::builder(),
            ]),
            // On a translation: the default language's page beside the content.
            SourcePanel::make(),
        ])->disabled(static fn (?Page $record): bool => $record?->trashed() === true);
    }

    public static function table(Table $table): Table
    {
        $single = CmsAdmin::sites()->count() === 1;

        return $table
            ->columns([
                TextColumn::make('title')->label(langText('admin.pages.fields.title'))->searchable()->sortable(),
                TextColumn::make('slug')->label(langText('admin.pages.fields.slug'))->searchable(),
                TextColumn::make('locale')->label(langText('admin.pages.fields.language'))->visible(static fn (): bool => CmsAdmin::isMultilingual()),
                TranslationColumn::make(),
                TextColumn::make('sites.name')->label(langText('admin.pages.fields.sites'))->badge()->visible( ! $single),
                IconColumn::make('home')
                    ->label(langText('admin.pages.table.home'))
                    ->boolean()
                    ->state(static fn (Page $record): bool => SiteLocale::query()->where('home_page_id', $record->id)->whereIn('site_id', CmsAdmin::sites()->modelKeys())->exists()),
                IconColumn::make('is_published')->label(langText('admin.pages.fields.published'))->boolean(),
                TextColumn::make('site_sort')->label(langText('admin.pages.fields.sort'))->sortable()->visible($single),
                TextColumn::make('updated_at')->label(langText('admin.pages.table.updatedAt'))->dateTime()->sortable(),
            ])
            ->defaultSort($single ? 'site_sort' : 'title')
            ->filters([
                TrashedFilter::make(),
                SelectFilter::make('site')
                    ->label(langText('admin.pages.fields.site'))
                    ->options(static fn (): array => CmsAdmin::siteOptions())
                    ->query(static fn (Builder $query, array $data): Builder => is_numeric($data['value'] ?? null)
                        ? $query->whereHas('sites', static fn (Builder $sites): Builder => $sites->whereKey((int) $data['value']))
                        : $query)
                    ->visible( ! $single),
                SelectFilter::make('locale')
                    ->label(langText('admin.pages.fields.language'))
                    ->options(static fn (): array => self::languageOptions())
                    ->visible(static fn (): bool => CmsAdmin::isMultilingual()),
                SelectFilter::make('needs_translation')
                    ->label(langText('admin.pages.filters.needsTranslation'))
                    ->options(static fn (): array => self::languageOptions())
                    ->query(static fn (Builder $query, array $data): Builder => is_string($data['value'] ?? null) && $data['value'] !== ''
                        ? self::needingTranslation($query, $data['value'])
                        : $query)
                    ->visible(static fn (): bool => CmsAdmin::isMultilingual()),
            ])
            ->recordActions([EditAction::make()])
            ->toolbarActions([BulkActionGroup::make([DeleteBulkAction::make()])]);
    }

    /**
     * The default-language pages that fall back (no published translation) or whose translation is outdated in `$locale`, on the sites that have it.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function needingTranslation(Builder $query, string $locale): Builder
    {
        // The translations of the site in view only, as the Languages column sees them (Translations::visiblePages()).
        $site = Translations::soleSiteInView();
        $translation = static fn (QueryBuilder $pages): QueryBuilder => $pages
            ->from('pages as translation')
            ->whereColumn('translation.translation_key', 'pages.translation_key')
            ->where('translation.locale', $locale)
            ->whereNull('translation.deleted_at')
            ->when($site !== null, static fn (QueryBuilder $visible): QueryBuilder => $visible->whereExists(static fn (QueryBuilder $placed): QueryBuilder => $placed
                ->from('page_site as translation_site')
                ->whereColumn('translation_site.page_id', 'translation.id')
                ->where('translation_site.site_id', $site)));

        return $query
            ->where('pages.locale', '!=', $locale)
            // The page is in the default language of one of its sites that has the language.
            ->whereExists(static fn (QueryBuilder $placements): QueryBuilder => $placements
                ->from('page_site')
                ->join('site_locales as source_locale', 'source_locale.site_id', '=', 'page_site.site_id')
                ->join('site_locales as target_locale', 'target_locale.site_id', '=', 'page_site.site_id')
                ->whereColumn('page_site.page_id', 'pages.id')
                ->where('source_locale.position', 0)
                ->whereColumn('source_locale.locale', 'pages.locale')
                ->where('target_locale.locale', $locale))
            ->where(static fn (Builder $states): Builder => $states
                ->where(static fn (Builder $fallsBack): Builder => $fallsBack->where('pages.offer_in_other_locales', true)
                    // An unpublished translation is no translation: the site falls back to the default language there.
                    ->whereNotExists(static fn (QueryBuilder $published): QueryBuilder => $translation($published)->where('translation.is_published', true)))
                ->orWhereExists(static fn (QueryBuilder $outdated): QueryBuilder => $translation($outdated)->whereColumn('translation.updated_at', '<', 'pages.updated_at')));
    }

    /** @return Builder<Model> */
    public static function getEloquentQuery(): Builder
    {
        // Deleted pages stay reachable (TrashedFilter): their history can bring one back.
        $query = parent::getEloquentQuery()->withoutGlobalScopes([SoftDeletingScope::class]);
        $sites = CmsAdmin::sites();

        if ($sites->count() !== 1) {
            return $query;
        }

        $site = $sites->firstOrFail();

        // The pages of the one site in view, in their order on it.
        return $query
            ->whereHas('sites', static fn (Builder $onSite): Builder => $onSite->whereKey($site->id))
            ->select('pages.*')
            ->addSelect(['site_sort' => DB::table('page_site')->select('sort')->whereColumn('page_site.page_id', 'pages.id')->where('page_site.site_id', $site->id)->limit(1)]);
    }

    /**
     * The form's placement fields of the page on the sites in view, for the record (or a new page).
     *
     * @return array{placement?: array{sort: int, in_menu: bool, is_home: bool}, sites?: list<array{site_id: int, sort: int, in_menu: bool, is_home: bool}>}
     */
    public static function placementsForForm(Page $page): array
    {
        $sites = CmsAdmin::sites();
        $placements = [];

        foreach ($page->sites()->get() as $site) {
            $placements[] = [
                'site_id' => $site->id,
                'sort' => $site->placementSort(),
                'in_menu' => $site->placementInMenu(),
                'is_home' => SiteLocale::query()->where('site_id', $site->id)->where('home_page_id', $page->id)->exists(),
            ];
        }

        if ($sites->count() === 1) {
            $mine = array_values(array_filter($placements, static fn (array $placement): bool => $placement['site_id'] === $sites->firstOrFail()->id));
            $first = $mine[0] ?? ['sort' => 0, 'in_menu' => true, 'is_home' => false];

            return ['placement' => ['sort' => $first['sort'], 'in_menu' => $first['in_menu'], 'is_home' => $first['is_home']]];
        }

        return ['sites' => $placements];
    }

    /**
     * The `sites` of SavePageCommand from the form's data: the one site in view (the only site, or the tenant of the `scoped`
     * mode, where a page has exactly one site), or the repeater of the `shared` mode with several sites.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withPlacements(array $data): array
    {
        $placement = $data['placement'] ?? null;
        unset($data['placement']);
        $sites = CmsAdmin::sites();

        if (is_array($placement) && $sites->count() === 1) {
            $data['sites'] = [['site_id' => $sites->firstOrFail()->id, ...$placement]];
        }

        return $data;
    }

    /** @return array<RelationManager|class-string<RelationManager>> */
    public static function getRelations(): array
    {
        return [RevisionsRelationManager::class];
    }

    /** @return array<string, PageRegistration> */
    public static function getPages(): array
    {
        return [
            'index' => ListPages::route('/'),
            'create' => CreatePage::route('/create'),
            'edit' => EditPage::route('/{record}/edit'),
        ];
    }

    /** @return list<Field> */
    private static function placementFields(): array
    {
        return [
            TextInput::make('sort')->label(langText('admin.pages.fields.sort'))->numeric()->integer()->minValue(0)->default(0)->required(),
            Toggle::make('in_menu')->label(langText('admin.pages.fields.inMenu'))->default(true)->inline(false),
            Toggle::make('is_home')->label(langText('admin.pages.fields.isHome'))->inline(false)->helperText(langText('admin.pages.fields.isHomeHelp')),
        ];
    }

    /**
     * The languages of the sites in view, the default ones first.
     *
     * @return array<string, string>
     */
    private static function languageOptions(): array
    {
        $options = [];

        foreach (SiteLocale::query()->whereIn('site_id', CmsAdmin::sites()->modelKeys())->orderBy('position')->get() as $siteLocale) {
            $options[$siteLocale->locale] = $siteLocale->locale;
        }

        return $options;
    }
}
