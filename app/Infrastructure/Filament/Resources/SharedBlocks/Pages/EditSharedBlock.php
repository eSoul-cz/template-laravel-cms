<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Resources\SharedBlocks\Pages;

use App\Application\Cms\ContentChanges;
use App\Domain\Cms\InvalidSharedBlock;
use App\Domain\CQRS\Command\Cms\DeleteSharedBlockCommand;
use App\Domain\CQRS\Command\Cms\SaveSharedBlockCommand;
use App\Infrastructure\Filament\CmsAdmin;
use App\Infrastructure\Filament\Resources\SharedBlocks\SharedBlockResource;
use App\Infrastructure\Filament\Translations\TranslationSwitcher;
use App\Infrastructure\Localization\MessageText;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\SharedBlock;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\On;
use LogicException;

final class EditSharedBlock extends EditRecord
{
    /** Dispatched by the history after it restores a revision: the form is behind the stored block. */
    public const string REVISION_RESTORED = 'shared-block-revision-restored';

    protected static string $resource = SharedBlockResource::class;

    /** Whether the save changed what a site shows: the block is on a published page. */
    private bool $publishes = false;

    /** A later save would otherwise write the name and blocks the form still holds over the restored revision. */
    #[On(self::REVISION_RESTORED)]
    public function refreshAfterRestore(): void
    {
        $this->refreshFormData(['name', 'blocks']);
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return ($this->publishes ? CmsAdmin::publishingTitle() : null) ?? parent::getSavedNotificationTitle();
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        $record = $this->getRecord();
        $languages = $record instanceof SharedBlock
            ? TranslationSwitcher::actions($record, static fn (Page|SharedBlock $version): string => SharedBlockResource::getUrl('edit', ['record' => $version]))
            : [];

        return [
            ...$languages,
            Action::make('delete')
                ->label(__('filament-actions::delete.single.label'))
                ->icon(Heroicon::OutlinedTrash)
                ->color('danger')
                ->requiresConfirmation()
                ->visible(fn (): bool => SharedBlockResource::canDelete($this->getRecord()))
                ->action(function (): void {
                    try {
                        $record = $this->getRecord();
                        CommandBus::dispatch(new DeleteSharedBlockCommand($record instanceof SharedBlock ? $record->id : 0));
                    } catch (InvalidSharedBlock $invalid) {
                        Notification::make()->danger()->title(langText('admin.sharedBlocks.notifications.cannotDelete'))->body(MessageText::lines($invalid->problems))->persistent()->send();

                        return;
                    }

                    Notification::make()->success()->title(langText('admin.sharedBlocks.notifications.deleted'))->send();
                    $this->redirect(SharedBlockResource::getUrl('index'));
                }),
        ];
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if ( ! $record instanceof SharedBlock) {
            throw new LogicException('The shared block form edits a shared block.');
        }

        if ( ! SharedBlockResource::canEdit($record)) {
            throw new Halt();
        }

        $user = auth()->user();
        // The language of an existing shared block does not change.
        unset($data['locale']);
        $announced = ContentChanges::announced();

        try {
            CommandBus::dispatch(new SaveSharedBlockCommand($record->id, $data, $user instanceof User ? $user : null));
        } catch (InvalidSharedBlock $invalid) {
            Notification::make()->danger()->title(langText('admin.sharedBlocks.notifications.invalid'))->body(MessageText::lines($invalid->problems))->persistent()->send();

            throw new Halt();
        }

        $this->publishes = ContentChanges::announced() > $announced;

        return $record->refresh();
    }
}
