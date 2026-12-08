<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Resources\SiteSettings\Pages;

use App\Application\Cms\ContentChanges;
use App\Infrastructure\Filament\CmsAdmin;
use App\Infrastructure\Filament\Resources\SiteSettings\SiteSettingResource;
use App\Infrastructure\Models\SiteSetting;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

/** The settings of a site: the record is its default language's row, the tabs of the other languages are their rows. */
final class EditSiteSetting extends EditRecord
{
    protected static string $resource = SiteSettingResource::class;

    /** Whether the save changed what a site shows: only the exported fields do, not the form recipients. */
    private bool $publishes = false;

    protected function getSavedNotificationTitle(): ?string
    {
        return ($this->publishes ? CmsAdmin::publishingTitle() : null) ?? parent::getSavedNotificationTitle();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();
        $others = $record instanceof SiteSetting ? SiteSettingResource::otherLocales($record) : [];

        if ($others === []) {
            return $data;
        }

        $rows = SiteSetting::query()->where('site_id', $record->getAttribute('site_id'))->whereIn('locale', $others)->get()->keyBy('locale');
        $translations = [];

        foreach ($others as $locale) {
            $row = $rows->get($locale);
            $translations[$locale] = $row instanceof SiteSetting ? $row->only(SiteSettingResource::TRANSLATED) : [];
        }

        return [...$data, 'locales' => $translations];
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if ( ! $record instanceof SiteSetting) {
            throw new LogicException('The settings form edits site settings.');
        }

        $locales = is_array($data['locales'] ?? null) ? $data['locales'] : [];
        unset($data['locales']);

        $announced = ContentChanges::announced();

        DB::transaction(static function () use ($record, $data, $locales): void {
            $record->update($data);

            foreach (array_intersect(array_keys($locales), SiteSettingResource::otherLocales($record)) as $locale) {
                $values = is_array($locales[$locale]) ? array_intersect_key($locales[$locale], array_flip(SiteSettingResource::TRANSLATED)) : [];
                SiteSetting::query()->updateOrCreate(['site_id' => $record->site_id, 'locale' => $locale], ['site_name' => '', ...$values]);
            }
        });

        $this->publishes = ContentChanges::announced() > $announced;

        return $record->refresh();
    }
}
