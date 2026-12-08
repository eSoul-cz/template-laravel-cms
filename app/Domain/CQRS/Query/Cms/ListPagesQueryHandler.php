<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Cms;

use App\Application\Dto\Cms\PageSummary;
use App\Domain\Cms\RevisionStatus;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\PageRevision;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\SiteLocale;
use Esoul\Cqrs\Attributes\HandlesQuery;
use Esoul\Cqrs\Contracts\QueryHandlerInterface;
use Esoul\Cqrs\Contracts\QueryInterface;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

#[HandlesQuery(ListPagesQuery::class)]
final readonly class ListPagesQueryHandler implements QueryHandlerInterface
{
    /** @return list<PageSummary> */
    public function handle(QueryInterface $query): array
    {
        if ( ! $query instanceof ListPagesQuery) {
            throw new LogicException('Unsupported query: ' . $query::class);
        }

        $withPending = PageRevision::query()->where('status', RevisionStatus::Pending)->pluck('page_id')->flip();
        $site = $query->siteId === null ? null : Site::query()->findOrFail($query->siteId);
        $homes = SiteLocale::query()
            ->whereNotNull('home_page_id')
            ->when($site !== null, static fn (Builder $locales): Builder => $locales->where('site_id', $site?->id))
            ->pluck('home_page_id')
            ->flip();
        $pages = $site === null
            ? Page::query()->with('sites:id')->orderBy('id')->get()
            : $site->pages()->with('sites:id')->orderByPivot('sort')->orderBy('pages.id')->get();

        return array_values($pages
            ->map(static fn (Page $page): PageSummary => new PageSummary(
                $page->id,
                $page->title,
                $page->slug,
                $page->is_published,
                $homes->has($page->id),
                $page->updated_at,
                $withPending->has($page->id),
                array_values(array_map(intval(...), $page->sites->modelKeys())),
            ))
            ->all());
    }
}
