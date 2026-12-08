<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Resources\Pages\Pages;

use App\Application\Cms\ContentChanges;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\RevisionSource;
use App\Domain\CQRS\Command\Cms\SavePageCommand;
use App\Infrastructure\Filament\CmsAdmin;
use App\Infrastructure\Filament\Resources\Pages\PageResource;
use App\Infrastructure\Filament\Translations\TranslationSwitcher;
use App\Infrastructure\Localization\MessageText;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\SharedBlock;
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

    /** Whether the save changed what a site shows: a published page saved, or one taken offline; a draft changes nothing. */
    private bool $publishes = false;

    protected function getSavedNotificationTitle(): ?string
    {
        return ($this->publishes ? CmsAdmin::publishingTitle() : null) ?? parent::getSavedNotificationTitle();
    }

    protected function getHeaderActions(): array
    {
        $record = $this->getRecord();
        $languages = $record instanceof Page
            ? TranslationSwitcher::actions($record, static fn (Page|SharedBlock $version): string => PageResource::getUrl('edit', ['record' => $version]))
            : [];

        return [...$languages, DeleteAction::make()];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        return $record instanceof Page ? [...$data, ...PageResource::placementsForForm($record)] : $data;
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if ( ! $record instanceof Page) {
            throw new LogicException('The page form edits a page.');
        }

        // Deleted pages stay in the list for their history, but they are written back only by a restore, which brings the page back.
        if ($record->trashed()) {
            Notification::make()->warning()->title(langText('admin.pages.notifications.deletedTitle'))->body(langText('admin.pages.notifications.deletedBody'))->persistent()->send();

            throw new Halt();
        }

        $user = auth()->user();
        $announced = ContentChanges::announced();

        try {
            CommandBus::dispatch(new SavePageCommand($record->id, PageResource::withPlacements($data), RevisionSource::Admin, $user instanceof User ? $user : null));
        } catch (InvalidPageContent $invalid) {
            Notification::make()->danger()->title(langText('admin.pages.notifications.invalid'))->body(MessageText::lines($invalid->problems))->persistent()->send();

            // Stops the save without an error page, like halt() does.
            throw new Halt();
        }

        $this->publishes = ContentChanges::announced() > $announced;

        return $record->refresh();
    }
}
