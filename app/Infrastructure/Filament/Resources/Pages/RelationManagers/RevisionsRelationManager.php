<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Resources\Pages\RelationManagers;

use App\Domain\Cms\RevisionSource;
use App\Domain\Cms\RevisionStatus;
use App\Infrastructure\Filament\Resources\Pages\RevisionActions;
use App\Infrastructure\Models\PageRevision;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** History of a page: who saved which content (a person, or an assistant for a person), a one-step restore of any revision and the acceptance of an assistant's pending revision. */
final class RevisionsRelationManager extends RelationManager
{
    protected static string $relationship = 'revisions';

    protected static ?string $title = 'History';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with(['user', 'decidedBy', 'page']))
            ->columns([
                TextColumn::make('created_at')->label('Saved')->dateTime('Y-m-d H:i:s'),
                TextColumn::make('source')
                    ->badge()
                    ->formatStateUsing(static fn (RevisionSource $state): string => $state->label())
                    ->color(static fn (RevisionSource $state): string => $state->color()),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(static fn (RevisionStatus $state): string => $state->label())
                    ->color(static fn (RevisionStatus $state): string => $state->color()),
                TextColumn::make('author')
                    ->label('Author')
                    ->state(static fn (PageRevision $record): ?string => $record->authorLabel())
                    ->placeholder('—'),
                TextColumn::make('decidedBy.name')->label('Decided by')->placeholder('—'),
                TextColumn::make('title'),
                TextColumn::make('slug'),
                TextColumn::make('blocks')
                    ->label('Blocks')
                    ->getStateUsing(static fn (PageRevision $record): int => count($record->blocks ?? [])),
            ])
            ->recordClasses(static fn (PageRevision $record): ?string => $record->status === RevisionStatus::Pending ? 'bg-warning-50 dark:bg-warning-400/10' : null)
            ->defaultSort('id', 'desc')
            ->paginated([10, 25])
            ->recordActions([
                RevisionActions::review(),
                RevisionActions::accept(toPage: true),
                RevisionActions::reject(),
                RevisionActions::restore(),
            ]);
    }
}
