<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Cms;

use App\Application\Dto\Cms\PageChange;
use App\Domain\Cms\RevisionSource;
use App\Domain\Cms\RevisionStatus;
use App\Domain\CQRS\Cms\CurrentPublish;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\PageRevision;
use Carbon\CarbonInterface;
use Esoul\Cqrs\Attributes\HandlesQuery;
use Esoul\Cqrs\Contracts\QueryHandlerInterface;
use Esoul\Cqrs\Contracts\QueryInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use LogicException;

#[HandlesQuery(GetChangesSincePublishQuery::class)]
final readonly class GetChangesSincePublishQueryHandler implements QueryHandlerInterface
{
    public function __construct(private CurrentPublish $publishes) {}

    /** @return list<PageChange> */
    public function handle(QueryInterface $query): array
    {
        if ( ! $query instanceof GetChangesSincePublishQuery) {
            throw new LogicException('Unsupported query: ' . $query::class);
        }

        $since = $this->publishes->lastSuccessful($query->siteId)?->started_at;

        // A change without a revision (a page written outside the commands, a deletion) shows by `updated_at` and `deleted_at`.
        $candidates = Page::query()
            ->withTrashed()
            ->onSite($query->siteId)
            ->when(
                $since === null,
                static fn (Builder $pages): Builder => $pages->whereNull('deleted_at'),
                static fn (Builder $pages): Builder => $pages->where(static fn (Builder $changed): Builder => $changed
                    ->where('updated_at', '>', $since)
                    ->orWhere('deleted_at', '>', $since)),
            )
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        $pages = $this->affectingTheSite($candidates, $since);

        /** @var array<int, list<PageRevision>> $revisions newest first */
        $revisions = [];

        foreach (
            PageRevision::query()
                ->whereIn('page_id', $pages->modelKeys())
                // A pending revision is not a change of the site until a person accepts it.
                ->where('status', RevisionStatus::Applied)
                ->when($since !== null, static fn (Builder $revisions): Builder => $revisions->where('created_at', '>', $since))
                ->with('user')
                ->orderByDesc('id')
                ->get() as $revision
        ) {
            $revisions[$revision->page_id][] = $revision;
        }

        $changes = [];

        foreach ($pages as $page) {
            $own = $revisions[$page->id] ?? [];

            $changes[] = new PageChange(
                pageId: $page->id,
                title: $page->title,
                slug: $page->slug,
                created: $since === null || $page->created_at?->greaterThan($since) === true,
                deleted: $page->trashed(),
                sources: array_values(array_unique(array_map(static fn (PageRevision $revision): RevisionSource => $revision->source, $own), SORT_REGULAR)),
                revisions: count($own),
                lastAuthor: ($own[0] ?? null)?->authorLabel(),
                changedAt: $page->trashed() ? $page->deleted_at : $page->updated_at,
            );
        }

        return $changes;
    }

    /**
     * The pages the export has now or had at the last publish; a page that is not published and was not either (a draft page)
     * is no change of the site. A page without a revision from before the publish counts as it was published then, unless it was
     * created after the publish.
     *
     * @param  Collection<int, Page>  $candidates
     * @return Collection<int, Page>
     */
    private function affectingTheSite(Collection $candidates, ?CarbonInterface $since): Collection
    {
        if ($since === null) {
            return $candidates->filter(static fn (Page $page): bool => $page->is_published)->values();
        }

        $latest = PageRevision::query()
            ->whereIn('page_id', $candidates->modelKeys())
            ->where('status', RevisionStatus::Applied)
            ->where('created_at', '<=', $since)
            ->groupBy('page_id')
            ->selectRaw('max(id) as id')
            ->pluck('id');

        /** @var array<int, bool> $wasPublished */
        $wasPublished = PageRevision::query()->whereIn('id', $latest)->get(['page_id', 'is_published'])->mapWithKeys(static fn (PageRevision $revision): array => [$revision->page_id => $revision->is_published])->all();

        return $candidates
            ->filter(static fn (Page $page): bool => $page->is_published || ($wasPublished[$page->id] ?? ($page->created_at === null || $page->created_at->lessThanOrEqualTo($since))))
            ->values();
    }
}
