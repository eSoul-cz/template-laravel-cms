<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Resources\Sites\Pages;

use App\Domain\Cms\InvalidSiteLocales;
use App\Domain\CQRS\Command\Cms\SaveSiteLocalesCommand;
use App\Infrastructure\Filament\Resources\Sites\SiteResource;
use App\Infrastructure\Localization\MessageText;
use App\Infrastructure\Models\Site;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

final class EditSite extends EditRecord
{
    protected static string $resource = SiteResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        return $record instanceof Site ? [...$data, 'locales' => SiteResource::localesOf($record)] : $data;
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if ( ! $record instanceof Site) {
            throw new LogicException('The site form edits a site.');
        }

        $locales = SiteResource::localesFromForm($data['locales'] ?? null);
        // The key names the site's secrets and its publisher: it never changes.
        unset($data['locales'], $data['users'], $data['key']);

        try {
            DB::transaction(static function () use ($record, $data, $locales): void {
                $record->update($data);
                CommandBus::dispatch(new SaveSiteLocalesCommand($record->id, $locales));
            });
        } catch (InvalidSiteLocales $invalid) {
            Notification::make()->danger()->title(langText('admin.sites.notification.languagesInvalid'))->body(MessageText::lines($invalid->problems))->persistent()->send();

            throw new Halt();
        }

        return $record->refresh();
    }
}
