<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Cms;

use App\Domain\Cms\Message;
use App\Domain\Cms\PageRevisionNotRestorable;
use App\Domain\Cms\RevisionSource;
use App\Domain\Cms\RevisionStatus;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\PageRevision;
use App\Infrastructure\Models\User;
use Illuminate\Database\Eloquent\Builder;

/** Writes and finds the revisions of a page; shared by the commands that change a page, so a snapshot is defined in one place. */
final readonly class PageRevisions
{
    /** The attributes a revision keeps and an admin restore writes back (not `is_home` and `sort`: the place of a page is not its content). */
    public const array SNAPSHOT = ['title', 'slug', 'description', 'noindex', 'og_image', 'blocks', 'is_published'];

    /** The attributes a proposal of an assistant may change; the rest of the snapshot of a proposal is copied from the live page. */
    public const array PROPOSABLE = ['title', 'slug', 'description', 'blocks'];

    /** Identifies the content of a proposal (title, slug, description, blocks), so that an acceptance names what the person saw. */
    public static function contentHash(PageRevision $revision): string
    {
        return hash('sha256', (string) json_encode(self::canonical($revision->only(self::PROPOSABLE))));
    }

    /** An applied revision: the content a page has after a write. */
    public function record(Page $page, RevisionSource $source, ?User $author, ?string $assistant = null): PageRevision
    {
        return PageRevision::query()->create([
            'page_id' => $page->id,
            'user_id' => $author?->id,
            'assistant' => $assistant,
            'source' => $source,
            ...$page->only(self::SNAPSHOT),
        ]);
    }

    /**
     * The proposal that waits for approval (at most one per page). A command that changes it calls this with the page
     * locked and `$lock` true, so the locks are always taken page first, revision second, and a decision that is
     * being made at the same time is waited for and seen.
     */
    public function pending(Page $page, bool $lock = false): ?PageRevision
    {
        return PageRevision::query()
            ->where('page_id', $page->id)
            ->where('status', RevisionStatus::Pending)
            ->when($lock, static fn (Builder $revisions): Builder => $revisions->lockForUpdate())
            ->first();
    }

    /**
     * A slug is unique per site and language (as `PageContent` checks it): another page of the page's language on one of its
     * sites must not have it.
     *
     * @throws PageRevisionNotRestorable
     */
    public function assertSlugAvailable(PageRevision $revision): void
    {
        $page = Page::withTrashed()->findOrFail($revision->page_id);

        $taken = Page::withTrashed()
            ->where('slug', $revision->slug)
            ->where('locale', $page->locale)
            ->whereKeyNot($page->id)
            ->whereHas('sites', static fn (Builder $sites): Builder => $sites->whereKey($page->siteIds()))
            ->exists();

        if ($taken) {
            throw new PageRevisionNotRestorable(new Message('problems.revision.slugTaken', ['slug' => $revision->slug]));
        }
    }

    /**
     * Whether two sets of proposable attributes are the same content (the order of keys inside a block does not matter).
     *
     * @param  array<string, mixed>  $first
     * @param  array<string, mixed>  $second
     */
    public function same(array $first, array $second): bool
    {
        return json_encode(self::canonical(array_intersect_key($first, array_flip(self::PROPOSABLE)))) === json_encode(self::canonical(array_intersect_key($second, array_flip(self::PROPOSABLE))));
    }

    private static function canonical(mixed $value): mixed
    {
        if ( ! is_array($value)) {
            return $value;
        }

        $value = array_map(self::canonical(...), $value);

        if ( ! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
