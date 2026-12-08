<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Translations;

use App\Infrastructure\Filament\CmsAdmin;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\SharedBlock;
use App\Infrastructure\Models\SiteLocale;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The {@see Translations} of the rows of a list page, from four queries instead of four per row. The versions are loaded
 * without their `blocks`, which the status does not need.
 */
final class TranslationBatch
{
    private const array PAGE_COLUMNS = ['id', 'translation_key', 'locale', 'is_published', 'offer_in_other_locales', 'updated_at', 'deleted_at'];

    private const array BLOCK_COLUMNS = ['id', 'translation_key', 'locale', 'updated_at', 'deleted_at'];

    /** @var array<int, list<int>> the sites of each page (the ids of the pages), the ones in view only */
    private array $pageSites = [];

    /** @var Collection<int, SiteLocale> */
    private Collection $siteLocales;

    /** @var Collection<string, Collection<int, Page|SharedBlock>> the versions by translation key */
    private Collection $versions;

    /** @var list<int> */
    private array $inView;

    /** @param  list<Page|SharedBlock>  $rows */
    public function __construct(array $rows)
    {
        $records = new Collection($rows);
        $keys = $records->map(static fn (Page|SharedBlock $record): string => $record->translation_key)->unique()->values()->all();
        $this->inView = array_values(CmsAdmin::sites()->modelKeys());
        $this->siteLocales = SiteLocale::query()->whereIn('site_id', $this->inView)->orderBy('position')->orderBy('site_id')->get();
        $pages = $records->filter(static fn (Page|SharedBlock $record): bool => $record instanceof Page)->map(static fn (Page|SharedBlock $record): int => $record->id)->values()->all();

        foreach (DB::table('page_site')->whereIn('page_id', $pages)->whereIn('site_id', $this->inView)->get(['page_id', 'site_id']) as $row) {
            $this->pageSites[self::int($row->page_id)][] = self::int($row->site_id);
        }

        $versions = $records->first() instanceof SharedBlock
            ? SharedBlock::query()->whereIn('translation_key', $keys)->get(self::BLOCK_COLUMNS)
            : Translations::visiblePages(Page::withTrashed()->whereIn('translation_key', $keys))->get(self::PAGE_COLUMNS);

        /** @var Collection<string, Collection<int, Page|SharedBlock>> $grouped */
        $grouped = $versions->groupBy('translation_key');
        $this->versions = $grouped;
    }

    public function translations(Page|SharedBlock $record): Translations
    {
        $siteIds = $record instanceof Page ? ($this->pageSites[$record->id] ?? []) : $this->inView;

        return Translations::from(
            $record,
            $this->siteLocales->filter(static fn (SiteLocale $row): bool => in_array($row->site_id, $siteIds, true))->values(),
            $this->versions->get($record->translation_key, new Collection()),
        );
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
