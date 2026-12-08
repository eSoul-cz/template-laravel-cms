<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Pages;

use App\Domain\Cms\Diff\FieldChange;
use App\Domain\Cms\Diff\PageRevisionDiff;
use App\Domain\Cms\RevisionStatus;
use App\Domain\CQRS\Cms\PageRevisions;
use App\Domain\CQRS\Query\Cms\GetPendingRevisionsQuery;
use App\Infrastructure\Filament\CmsAdmin;
use App\Infrastructure\Filament\Resources\Pages\RevisionActions;
use App\Infrastructure\Models\PageRevision;
use BackedEnum;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The proposals of assistants that wait for a person: what each would change on its page, and Accept or Reject. A
 * proposal is not on the site and not an unpublished change until it is accepted.
 */
final class PendingChanges extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?int $navigationSort = 40;

    public static function getNavigationLabel(): string
    {
        return langText('admin.pendingChanges.navigationLabel');
    }

    public static function getNavigationBadge(): ?string
    {
        $count = count(QueryBus::execute(new GetPendingRevisionsQuery(CmsAdmin::tenant()?->id)));

        return $count === 0 ? null : (string) $count;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function getSlug(?Panel $panel = null): string
    {
        return 'pending-changes';
    }

    public function getTitle(): string
    {
        return langText('admin.pendingChanges.title');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                PageRevision::query()
                    ->where('status', RevisionStatus::Pending)
                    ->whereHas('page', static fn (Builder $pages): Builder => ($tenant = CmsAdmin::tenant()) === null ? $pages->withoutTrashed() : $pages->withoutTrashed()->onSite($tenant->id))
                    ->with(['page', 'user']),
            )
            ->heading(langText('admin.pendingChanges.heading'))
            ->description(langText('admin.pendingChanges.description'))
            ->emptyStateHeading(langText('admin.pendingChanges.emptyHeading'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('page.title')->label(langText('admin.pendingChanges.columns.page')),
                TextColumn::make('changes')
                    ->label(langText('admin.pendingChanges.columns.changes'))
                    ->state(static fn (PageRevision $record): string => implode(', ', array_map(
                        static fn (FieldChange $change): string => langText($change->labelKey),
                        PageRevisionDiff::between($record->page->only(PageRevisions::PROPOSABLE), $record->only(PageRevisions::PROPOSABLE)),
                    ))),
                TextColumn::make('author')->label(langText('admin.pendingChanges.columns.proposedBy'))->state(static fn (PageRevision $record): ?string => $record->authorLabel())->placeholder('—'),
                TextColumn::make('created_at')->label(langText('admin.pendingChanges.columns.proposed'))->dateTime('Y-m-d H:i'),
            ])
            ->recordActions([
                RevisionActions::review(),
                RevisionActions::accept(toPage: false),
                RevisionActions::reject(),
            ]);
    }
}
