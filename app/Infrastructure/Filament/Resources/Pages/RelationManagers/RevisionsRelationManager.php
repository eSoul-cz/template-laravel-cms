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
use Illuminate\Database\Eloquent\Model;

/** History of a page: who saved which content (a person, or an assistant for a person), a one-step restore of any revision and the acceptance of an assistant's pending revision. */
final class RevisionsRelationManager extends RelationManager
{
    protected static string $relationship = 'revisions';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return langText('admin.revisions.history.title');
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with(['user', 'decidedBy', 'page']))
            ->columns([
                TextColumn::make('created_at')->label(langText('admin.revisions.columns.saved'))->dateTime('Y-m-d H:i:s'),
                TextColumn::make('source')
                    ->label(langText('admin.revisions.columns.source'))
                    ->badge()
                    ->formatStateUsing(static fn (RevisionSource $state): string => langText($state->textKey()))
                    ->color(static fn (RevisionSource $state): string => $state->color()),
                TextColumn::make('status')
                    ->label(langText('admin.revisions.columns.status'))
                    ->badge()
                    ->formatStateUsing(static fn (RevisionStatus $state): string => langText($state->textKey()))
                    ->color(static fn (RevisionStatus $state): string => $state->color()),
                TextColumn::make('author')
                    ->label(langText('admin.revisions.columns.author'))
                    ->state(static fn (PageRevision $record): ?string => $record->authorLabel())
                    ->placeholder('—'),
                TextColumn::make('decidedBy.name')->label(langText('admin.revisions.columns.decidedBy'))->placeholder('—'),
                TextColumn::make('title')->label(langText('admin.revisions.columns.title')),
                TextColumn::make('slug')->label(langText('admin.revisions.columns.slug')),
                TextColumn::make('blocks')
                    ->label(langText('admin.revisions.columns.blocks'))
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
