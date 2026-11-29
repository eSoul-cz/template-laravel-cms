<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Cms;

use App\Application\Dto\Cms\SavedPage;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\RevisionSource;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\User;

/**
 * The one place that writes to the `pages` table: checks the content, fills the page and records the revision. The
 * commands that reach it are the admin's and the system's (SavePage, RestorePageRevision) and the acceptance of a
 * proposal by a person (ApprovePageRevision); an assistant never gets here, it creates draft pages and proposes
 * revisions. Call it inside a transaction with the page locked.
 */
final readonly class PageWriter
{
    public function __construct(
        private PageContent $content,
        private PageRevisions $revisions,
    ) {}

    /**
     * Creates (`$page` null) or updates a page and records an applied revision. A save that changes nothing records no
     * revision (the `SavedPage` has none).
     *
     * @param  array<string, mixed>  $attributes  fillable attributes of the page; a missing key is left alone
     *
     * @throws InvalidPageContent
     */
    public function save(?Page $page, array $attributes, RevisionSource $source, ?User $author, ?string $assistant = null): SavedPage
    {
        $page ??= new Page();

        if ( ! $this->apply($page, $attributes) && $page->exists) {
            return new SavedPage($page->id, null);
        }

        return new SavedPage($page->id, $this->revisions->record($page, $source, $author, $assistant)->id);
    }

    /**
     * Fills and saves the page when something changes; true when the page was written. The page is refreshed, so
     * that a new model has the column defaults that a revision snapshot reads.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws InvalidPageContent
     */
    public function apply(Page $page, array $attributes): bool
    {
        $attributes = $this->content->check(array_intersect_key($attributes, array_flip($page->getFillable())), $page);

        $page->fill($attributes);

        if ($page->exists && ! $page->isDirty()) {
            return false;
        }

        $page->save();
        $page->refresh();

        return true;
    }
}
