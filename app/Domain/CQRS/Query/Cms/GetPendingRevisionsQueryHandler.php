<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Cms;

use App\Application\Dto\Cms\PendingRevision;
use App\Domain\Cms\RevisionStatus;
use App\Domain\CQRS\Cms\RevisionDtos;
use App\Infrastructure\Models\PageRevision;
use Esoul\Cqrs\Attributes\HandlesQuery;
use Esoul\Cqrs\Contracts\QueryHandlerInterface;
use Esoul\Cqrs\Contracts\QueryInterface;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

#[HandlesQuery(GetPendingRevisionsQuery::class)]
final readonly class GetPendingRevisionsQueryHandler implements QueryHandlerInterface
{
    /** @return list<PendingRevision> */
    public function handle(QueryInterface $query): array
    {
        if ( ! $query instanceof GetPendingRevisionsQuery) {
            throw new LogicException('Unsupported query: ' . $query::class);
        }

        return array_values(PageRevision::query()
            ->where('status', RevisionStatus::Pending)
            ->whereHas('page', static fn (Builder $pages): Builder => $query->siteId === null ? $pages->withoutTrashed() : $pages->withoutTrashed()->onSite($query->siteId))
            ->with(['page', 'user'])
            ->orderByDesc('id')
            ->get()
            ->map(static fn (PageRevision $revision): PendingRevision => RevisionDtos::pending($revision, $revision->page))
            ->all());
    }
}
