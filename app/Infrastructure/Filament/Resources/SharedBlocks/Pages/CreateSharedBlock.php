<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Resources\SharedBlocks\Pages;

use App\Application\Cms\CmsSettings;
use App\Application\Cms\ContentChanges;
use App\Domain\Cms\InvalidSharedBlock;
use App\Domain\CQRS\Command\Cms\SaveSharedBlockCommand;
use App\Infrastructure\Filament\CmsAdmin;
use App\Infrastructure\Filament\Resources\SharedBlocks\SharedBlockResource;
use App\Infrastructure\Localization\MessageText;
use App\Infrastructure\Models\SharedBlock;
use App\Infrastructure\Models\SiteLocale;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

final class CreateSharedBlock extends CreateRecord
{
    /** The shared block this one translates (`?translate=<id>&language=<code>`, from "Translate to …"): nothing is saved before the form is. */
    #[Locked]
    #[Url(as: 'translate')]
    public ?int $translateSource = null;

    #[Locked]
    #[Url(as: 'language')]
    public ?string $translateLanguage = null;

    protected static string $resource = SharedBlockResource::class;

    /** Whether the save changed what a site shows: a new block is on no page yet, so usually it does not. */
    private bool $publishes = false;

    protected function fillForm(): void
    {
        $this->callHook('beforeFill');

        // Without a source the form takes its defaults (fill(null)); an array, even empty, skips them.
        $source = $this->translateSource === null ? null : $this->editableSource() ?? abort(404);
        $this->form->fill($source === null ? null : array_filter([
            'name' => $source->name,
            'locale' => $this->translateLanguage,
            'blocks' => $source->blocks ?? [],
        ], static fn (mixed $value): bool => $value !== null));

        $this->callHook('afterFill');
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return ($this->publishes ? CmsAdmin::publishingTitle() : null) ?? parent::getCreatedNotificationTitle();
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordCreation(array $data): Model
    {
        $user = auth()->user();
        // With one language the field is hidden: the block is in the default language of the sites.
        // The new variant joins the translations of the source: saving restores a deleted variant of that language.
        if ($this->translateSource !== null) {
            $source = $this->editableSource();

            if ($source === null) {
                Notification::make()->danger()->title(langText('admin.sharedBlocks.notifications.translationSourceGoneTitle'))->body(langText('admin.sharedBlocks.notifications.translationSourceGoneBody'))->persistent()->send();

                throw new Halt();
            }

            $data['translation_key'] = $source->translation_key;
        }

        $data['locale'] ??= SiteLocale::query()->where('position', 0)->orderBy('site_id')->value('locale') ?? CmsSettings::contentLocale();

        $announced = ContentChanges::announced();

        try {
            $id = CommandBus::dispatch(new SaveSharedBlockCommand(null, $data, $user instanceof User ? $user : null));
        } catch (InvalidSharedBlock $invalid) {
            Notification::make()->danger()->title(langText('admin.sharedBlocks.notifications.invalid'))->body(MessageText::lines($invalid->problems))->persistent()->send();

            throw new Halt();
        }

        $this->publishes = ContentChanges::announced() > $announced;

        return SharedBlock::query()->findOrFail($id);
    }

    /**
     * The block this one translates, when the editor may edit it: a new variant changes what the pages that use the block show
     * in that language (SharedBlockResource::canEdit). Null when it is gone; refused (403) when the editor may not.
     */
    private function editableSource(): ?SharedBlock
    {
        $source = SharedBlock::query()->find($this->translateSource);

        if ($source !== null && ! SharedBlockResource::canEdit($source)) {
            abort(403);
        }

        return $source;
    }
}
