<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Resources\SharedBlocks;

use App\Domain\Cms\Blocks\BlockCatalogue;
use App\Domain\Cms\PageLimits;
use App\Infrastructure\Filament\CmsAdmin;
use App\Infrastructure\Filament\Resources\Pages\PageBlocks;
use App\Infrastructure\Filament\Resources\SharedBlocks\Pages\CreateSharedBlock;
use App\Infrastructure\Filament\Resources\SharedBlocks\Pages\EditSharedBlock;
use App\Infrastructure\Filament\Resources\SharedBlocks\Pages\ListSharedBlocks;
use App\Infrastructure\Filament\Resources\SharedBlocks\RelationManagers\SharedBlockRevisionsRelationManager;
use App\Infrastructure\Filament\Translations\SourcePanel;
use App\Infrastructure\Filament\Translations\TranslationColumn;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\SharedBlock;
use App\Infrastructure\Models\SiteLocale;
use App\Infrastructure\Models\User;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Shared blocks (ADR-0011 Decision 6): blocks that pages of any site include with the `shared` block type. Never scoped to a
 * site. In the `scoped` site mode an editor may change one only when they are a member of every site that uses it;
 * administrators and the editors of the `shared` mode always may.
 */
final class SharedBlockResource extends Resource
{
    protected static ?string $model = SharedBlock::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquare2Stack;

    protected static ?int $navigationSort = 15;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Shared block')->columns(2)->schema([
                TextInput::make('name')
                    ->required()
                    ->maxLength(PageLimits::TITLE)
                    ->helperText('For the admin only: the site shows the blocks, not the name.'),
                Select::make('locale')
                    ->label('Language')
                    ->options(static fn (): array => self::languageOptions())
                    ->default(static fn (): ?string => array_key_first(self::languageOptions()))
                    ->required()
                    ->disabledOn('edit')
                    ->visible(static fn (): bool => CmsAdmin::isMultilingual()),
                TextInput::make('used_by')
                    ->label('Used by')
                    ->disabled()
                    ->dehydrated(false)
                    ->formatStateUsing(static fn (?SharedBlock $record): string => $record === null ? '—' : self::usage($record))
                    ->columnSpanFull()
                    ->visibleOn('edit'),
            ]),
            Section::make('Content')->schema([
                // A shared block holds the blocks of a page, never another shared block.
                PageBlocks::builder(resolve(BlockCatalogue::class)->without(BlockCatalogue::SHARED)),
            ]),
            // On a translation: the default language's version beside the content.
            SourcePanel::make(),
        ])->disabled(static fn (?SharedBlock $record): bool => $record !== null && ! self::canEdit($record));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('locale')->label('Language')->visible(static fn (): bool => CmsAdmin::isMultilingual()),
                TranslationColumn::make(),
                TextColumn::make('pages')->label('Used by')->state(static fn (SharedBlock $record): int => $record->usingPages()->count())->suffix(' pages'),
                TextColumn::make('updated_at')->dateTime()->sortable(),
            ])
            ->defaultSort('name')
            ->recordActions([EditAction::make()]);
    }

    /**
     * In the `scoped` mode: an administrator, or a member of every site whose pages use the block. Otherwise: anybody who
     * edits the content.
     */
    public static function canEdit(Model $record): bool
    {
        if ( ! $record instanceof SharedBlock || ! CmsAdmin::isScoped() || CmsAdmin::isAdministrator()) {
            return true;
        }

        $user = auth()->user();
        $sites = $record->usingPages()->flatMap(static fn (Page $page): array => $page->siteIds())->unique();

        return $user instanceof User && $sites->diff($user->sites()->pluck('sites.id'))->isEmpty();
    }

    public static function canDelete(Model $record): bool
    {
        return self::canEdit($record);
    }

    /** The pages that use the block, for the form. */
    public static function usage(SharedBlock $block): string
    {
        $pages = $block->usingPages();

        return $pages->isEmpty() ? 'No page' : $pages->map(static fn (Page $page): string => "{$page->title} (/{$page->slug}, {$page->locale})")->implode(', ');
    }

    /** @return array<RelationManager|class-string<RelationManager>> */
    public static function getRelations(): array
    {
        return [SharedBlockRevisionsRelationManager::class];
    }

    /** @return array<string, PageRegistration> */
    public static function getPages(): array
    {
        return [
            'index' => ListSharedBlocks::route('/'),
            'create' => CreateSharedBlock::route('/create'),
            'edit' => EditSharedBlock::route('/{record}/edit'),
        ];
    }

    /**
     * Every language of the sites, the default ones first.
     *
     * @return array<string, string>
     */
    private static function languageOptions(): array
    {
        $options = [];

        foreach (SiteLocale::query()->orderBy('position')->orderBy('site_id')->get() as $siteLocale) {
            $options[$siteLocale->locale] = $siteLocale->locale;
        }

        return $options;
    }
}
