<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Resources\SharedBlocks\RelationManagers;

use App\Domain\Cms\InvalidSharedBlock;
use App\Domain\CQRS\Command\Cms\SaveSharedBlockCommand;
use App\Infrastructure\Filament\Resources\SharedBlocks\Pages\EditSharedBlock;
use App\Infrastructure\Filament\Resources\SharedBlocks\SharedBlockResource;
use App\Infrastructure\Models\SharedBlockRevision;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** History of a shared block: who saved which content, and a one-step restore of any revision (itself a new revision). */
final class SharedBlockRevisionsRelationManager extends RelationManager
{
    protected static string $relationship = 'revisions';

    protected static ?string $title = 'History';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with(['user', 'sharedBlock']))
            ->columns([
                TextColumn::make('created_at')->label('Saved')->dateTime('Y-m-d H:i:s'),
                TextColumn::make('user.name')->label('Author')->placeholder('—'),
                TextColumn::make('name'),
                TextColumn::make('blocks')->label('Blocks')->getStateUsing(static fn (SharedBlockRevision $record): int => count($record->blocks ?? [])),
            ])
            ->defaultSort('id', 'desc')
            ->paginated([10, 25])
            ->recordActions([
                Action::make('restore')
                    ->label('Restore')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->requiresConfirmation()
                    ->modalDescription('The shared block gets the name and blocks of this revision, as a new revision. Every page that uses it changes.')
                    ->visible(static fn (SharedBlockRevision $record): bool => SharedBlockResource::canEdit($record->sharedBlock))
                    ->action(static function (SharedBlockRevision $record, RelationManager $livewire): void {
                        $user = auth()->user();

                        try {
                            CommandBus::dispatch(new SaveSharedBlockCommand($record->shared_block_id, ['name' => $record->name, 'blocks' => $record->blocks], $user instanceof User ? $user : null));
                        } catch (InvalidSharedBlock $invalid) {
                            Notification::make()->danger()->title('The revision cannot be restored')->body(implode("\n", $invalid->problems))->persistent()->send();

                            return;
                        }

                        $livewire->dispatch(EditSharedBlock::REVISION_RESTORED);
                        Notification::make()->success()->title('The revision was restored')->send();
                    }),
            ]);
    }
}
