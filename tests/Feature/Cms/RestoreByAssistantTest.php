<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\PageRevisionNotRestorable;
use App\Domain\Cms\RevisionSource;
use App\Domain\Cms\RevisionStatus;
use App\Domain\CQRS\Command\Cms\ApprovePageRevisionCommand;
use App\Domain\CQRS\Command\Cms\ProposePageRevisionCommand;
use App\Domain\CQRS\Command\Cms\RestorePageRevisionCommand;
use App\Domain\CQRS\Command\Cms\SavePageCommand;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\PageRevision;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Tests\Support\PageFixtures;
use Tests\TestCase;

/** A restore asked for by an assistant is a proposal like any other; a person's restore writes the page. */
final class RestoreByAssistantTest extends TestCase
{
    public function test_a_restore_by_an_assistant_is_a_pending_revision_and_the_page_is_not_written(): void
    {
        $user = User::factory()->create(['name' => 'Jana Nováková']);
        $page = PageFixtures::page('about', 'Old title');
        $first = PageRevision::query()->where('page_id', $page->id)->firstOrFail();
        CommandBus::dispatch(new SavePageCommand($page->id, ['title' => 'New title', 'blocks' => []], RevisionSource::Admin, null));

        $saved = CommandBus::dispatch(new RestorePageRevisionCommand($first->id, RevisionSource::Assistant, $user, 'Claude'));

        self::assertTrue($saved->pending);
        $page->refresh();
        self::assertSame('New title', $page->title, 'the page keeps its content until a person accepts');
        self::assertSame([], $page->blocks);
        $pending = PageRevision::query()->findOrFail($saved->revisionId);
        self::assertSame(RevisionStatus::Pending, $pending->status);
        self::assertSame('Old title', $pending->title);
        self::assertSame(PageFixtures::BLOCKS, $pending->blocks);
        self::assertSame('Jana Nováková via Claude', $pending->authorLabel());

        // Accepting it is the restore, and the history keeps everything.
        CommandBus::dispatch(new ApprovePageRevisionCommand($pending->id, User::factory()->create(), PageFixtures::hash($pending->id)));
        self::assertSame('Old title', $page->refresh()->title);
        self::assertSame(3, $page->revisions()->count());
    }

    public function test_a_person_restores_the_page_at_once_and_the_history_is_kept(): void
    {
        $page = PageFixtures::page('about', 'Old title');
        $first = PageRevision::query()->where('page_id', $page->id)->firstOrFail();
        CommandBus::dispatch(new SavePageCommand($page->id, ['title' => 'New title'], RevisionSource::Admin, null));

        $saved = CommandBus::dispatch(new RestorePageRevisionCommand($first->id, RevisionSource::Admin, User::factory()->create()));

        self::assertFalse($saved->pending);
        self::assertSame('Old title', $page->refresh()->title);
        self::assertSame(3, $page->revisions()->count());
    }

    public function test_an_assistant_does_not_bring_a_deleted_page_back(): void
    {
        $page = PageFixtures::page('about', 'About');
        $first = PageRevision::query()->where('page_id', $page->id)->firstOrFail();
        $page->delete();

        try {
            CommandBus::dispatch(new RestorePageRevisionCommand($first->id, RevisionSource::Assistant, User::factory()->create()));
            self::fail('Expected PageRevisionNotRestorable.');
        } catch (PageRevisionNotRestorable $blocked) {
            self::assertSame('problems.revision.pageDeletedForAssistant', $blocked->problem->key);
        }

        self::assertTrue($page->refresh()->trashed());
    }

    public function test_an_assistant_does_not_move_the_slug_of_a_published_page(): void
    {
        $page = PageFixtures::page('about', 'About');
        $first = PageRevision::query()->where('page_id', $page->id)->firstOrFail();
        // The revision has another slug than the page now.
        PageRevision::query()->whereKey($first->id)->update(['slug' => 'old-address']);

        $this->expectException(InvalidPageContent::class);
        CommandBus::dispatch(new RestorePageRevisionCommand($first->id, RevisionSource::Assistant, User::factory()->create()));
    }

    public function test_a_revision_that_waits_for_approval_is_not_restorable(): void
    {
        $user = User::factory()->create();
        $page = PageFixtures::page('about', 'About');
        $pending = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed'], $user));

        foreach ([RevisionSource::Admin, RevisionSource::Assistant] as $source) {
            try {
                CommandBus::dispatch(new RestorePageRevisionCommand($pending->revisionId ?? 0, $source, $user));
                self::fail('Expected PageRevisionNotRestorable.');
            } catch (PageRevisionNotRestorable $blocked) {
                self::assertSame('problems.revision.pendingDecide', $blocked->problem->key);
            }
        }

        self::assertSame('About', Page::query()->findOrFail($page->id)->title);
    }
}
