<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Cms;

use App\Application\Dto\Cms\PendingRevision;
use App\Application\Dto\Cms\RevisionSummary;
use App\Domain\Cms\Diff\FieldChange;
use App\Domain\Cms\Diff\PageRevisionDiff;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\PageRevision;

/** Turns a revision into the DTOs that the queries return, so each of them has one shape wherever a query builds it. */
final class RevisionDtos
{
    /** The page and its user relations must be loaded by the caller (`with(['user', 'decidedBy'])`). */
    public static function summary(PageRevision $revision): RevisionSummary
    {
        return new RevisionSummary(
            $revision->id,
            $revision->page_id,
            $revision->source,
            $revision->status,
            $revision->authorLabel(),
            $revision->assistant,
            $revision->decidedBy?->name,
            $revision->created_at,
            $revision->title,
            $revision->slug,
            $revision->is_published,
            $revision->noindex,
            count($revision->blocks ?? []),
        );
    }

    public static function pending(PageRevision $revision, Page $page): PendingRevision
    {
        /** @var list<array<string, mixed>> $blocks */
        $blocks = array_values($revision->blocks ?? []);

        return new PendingRevision(
            $revision->id,
            $page->id,
            $page->title,
            $revision->title,
            $revision->slug,
            $revision->description,
            $blocks,
            $revision->authorLabel(),
            $revision->assistant,
            array_map(static fn (FieldChange $change): string => $change->labelKey, PageRevisionDiff::between($page->only(PageRevisions::PROPOSABLE), $revision->only(PageRevisions::PROPOSABLE))),
            $revision->created_at,
            PageRevisions::contentHash($revision),
        );
    }
}
