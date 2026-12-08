<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Resources\SiteSettings\Pages;

use App\Infrastructure\Filament\Resources\SiteSettings\SiteSettingResource;
use Filament\Resources\Pages\ListRecords;

final class ListSiteSettings extends ListRecords
{
    protected static string $resource = SiteSettingResource::class;

    public function mount(): void
    {
        parent::mount();

        // One site in one language: its settings open directly.
        $rows = SiteSettingResource::getEloquentQuery()->limit(2)->get();

        if ($rows->count() === 1) {
            $this->redirect(SiteSettingResource::getUrl('edit', ['record' => $rows->firstOrFail()]));
        }
    }
}
