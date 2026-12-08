<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Resources\SharedBlocks\Pages;

use App\Infrastructure\Filament\Resources\SharedBlocks\SharedBlockResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListSharedBlocks extends ListRecords
{
    protected static string $resource = SharedBlockResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
