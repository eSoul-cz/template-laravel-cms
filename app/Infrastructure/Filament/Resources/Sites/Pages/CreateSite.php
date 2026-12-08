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
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class CreateSite extends CreateRecord
{
    protected static string $resource = SiteResource::class;

    /** @param  array<string, mixed>  $data */
    protected function handleRecordCreation(array $data): Model
    {
        $locales = SiteResource::localesFromForm($data['locales'] ?? null);
        unset($data['locales'], $data['users']);

        try {
            return DB::transaction(static function () use ($data, $locales): Site {
                $site = Site::query()->create($data);
                CommandBus::dispatch(new SaveSiteLocalesCommand($site->id, $locales));

                return $site;
            });
        } catch (InvalidSiteLocales $invalid) {
            Notification::make()->danger()->title(langText('admin.sites.notification.languagesInvalid'))->body(MessageText::lines($invalid->problems))->persistent()->send();

            throw new Halt();
        }
    }
}
