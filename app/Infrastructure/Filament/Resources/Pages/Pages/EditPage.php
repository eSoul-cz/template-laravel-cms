<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Resources\Pages\Pages;

use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\RevisionSource;
use App\Domain\CQRS\Command\Cms\SavePageCommand;
use App\Infrastructure\Filament\Resources\Pages\PageResource;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use LogicException;

final class EditPage extends EditRecord
{
    protected static string $resource = PageResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if ( ! $record instanceof Page) {
            throw new LogicException('The page form edits a page.');
        }

        // Deleted pages stay in the list for their history, but they are written back only by a restore, which brings the page back.
        if ($record->trashed()) {
            Notification::make()->warning()->title('This page is deleted')->body('Restore a revision in the History tab to bring it back.')->persistent()->send();

            throw new Halt();
        }

        $user = auth()->user();

        try {
            CommandBus::dispatch(new SavePageCommand($record->id, $data, RevisionSource::Admin, $user instanceof User ? $user : null));
        } catch (InvalidPageContent $invalid) {
            Notification::make()->danger()->title('The page is not valid')->body(implode("\n", $invalid->problems))->persistent()->send();

            // Stops the save without an error page, like halt() does.
            throw new Halt();
        }

        return $record->refresh();
    }
}
