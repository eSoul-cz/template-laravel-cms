<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Translations;

use App\Infrastructure\Filament\CmsAdmin;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\SharedBlock;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Support\Collection;

/** The status of a page or shared block in each language of its sites, for the lists (ADR-0012 Decision 5). */
final class TranslationColumn
{
    public static function make(): TextColumn
    {
        /** @var TranslationBatch|null $batch */
        $batch = null;

        return TextColumn::make('translations')
            ->label(langText('admin.translations.column.languages'))
            ->badge()
            ->state(static function (Page|SharedBlock $record, HasTable $livewire) use (&$batch): array {
                // One batch for the rows of the list page: the status needs the versions of all of them.
                if ($batch === null) {
                    $rows = $livewire->getTableRecords();
                    /** @var list<Page|SharedBlock> $list */
                    $list = $rows instanceof Collection ? $rows->values()->all() : array_values($rows->items());
                    $batch = new TranslationBatch($list);
                }

                $badges = [];

                foreach ($batch->translations($record)->states() as $locale => $state) {
                    $badges[] = "{$locale}: {$state->label()}";
                }

                return $badges;
            })
            ->color(static function (string $state): string {
                foreach (TranslationState::cases() as $case) {
                    if (str_ends_with($state, ": {$case->label()}")) {
                        return $case->color();
                    }
                }

                return 'gray';
            })
            ->visible(static fn (): bool => CmsAdmin::isMultilingual());
    }
}
