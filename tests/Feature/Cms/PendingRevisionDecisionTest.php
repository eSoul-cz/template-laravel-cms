<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\PageRevisionNotRestorable;
use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\RevisionSource;
use App\Domain\Cms\RevisionStatus;
use App\Domain\CQRS\Command\Cms\ApprovePageRevisionCommand;
use App\Domain\CQRS\Command\Cms\ProposePageRevisionCommand;
use App\Domain\CQRS\Command\Cms\RejectPageRevisionCommand;
use App\Domain\CQRS\Command\Cms\SavePageCommand;
use App\Domain\CQRS\Query\Cms\GetChangesSincePublishQuery;
use App\Domain\CQRS\Query\Cms\GetPublishOverviewQuery;
use App\Infrastructure\Filament\Pages\PublishWebsite;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\PageRevision;
use App\Infrastructure\Models\Publish;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Livewire\Livewire;
use Tests\Support\PageFixtures;
use Tests\Support\Problems;
use Tests\Support\Sites;
use Tests\TestCase;

final class PendingRevisionDecisionTest extends TestCase
{
    private const array NEW_BLOCKS = [['type' => 'heading', 'data' => ['level' => '3', 'text' => 'New heading']]];

    public function test_accepting_writes_the_page_and_keeps_the_attribution_of_the_proposal(): void
    {
        $proposer = User::factory()->create(['name' => 'Jana Nováková']);
        $approver = User::factory()->create(['name' => 'Petr Admin']);
        $page = PageFixtures::page('about', 'Old title', false);
        $page->update(['noindex' => true]);
        $pending = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'New title', 'slug' => 'about-us', 'description' => null, 'blocks' => self::NEW_BLOCKS], $proposer, 'Claude'));
        // The admin changes what a proposal cannot touch while it waits.
        $page->refresh()->update(['is_published' => true, 'noindex' => false]);

        $saved = CommandBus::dispatch(new ApprovePageRevisionCommand($pending->revisionId ?? 0, $approver, PageFixtures::hash($pending->revisionId ?? 0)));

        $page->refresh();
        self::assertSame('New title', $page->title);
        self::assertSame('about-us', $page->slug);
        self::assertNull($page->description);
        self::assertSame(self::NEW_BLOCKS, $page->blocks);
        self::assertTrue($page->is_published, 'the published state is not part of a proposal');
        self::assertFalse($page->noindex);
        self::assertSame($pending->revisionId, $saved->revisionId);
        self::assertFalse($saved->pending);

        $revision = PageRevision::query()->findOrFail($saved->revisionId);
        self::assertSame(RevisionStatus::Applied, $revision->status);
        self::assertSame(RevisionSource::Assistant, $revision->source);
        self::assertSame($proposer->id, $revision->user_id);
        self::assertSame($approver->id, $revision->decided_by);
        self::assertSame('Jana Nováková via Claude', $revision->authorLabel());
        self::assertSame('New title', $revision->title);
        self::assertTrue($revision->is_published, 'the history entry is the page as it is after the write');
        self::assertSame(0, PageRevision::query()->where('status', RevisionStatus::Pending)->count());
        self::assertSame(2, $page->revisions()->count(), 'the accepted proposal is one history entry, not two');
    }

    public function test_an_accepted_change_counts_as_a_change_since_the_publish_with_its_source(): void
    {
        $site = Sites::main();
        $proposer = User::factory()->create(['name' => 'Jana Nováková']);
        $this->travelTo('2026-11-29 08:00:00');
        $page = PageFixtures::page('about', 'About');
        $this->travelTo('2026-11-29 09:00:00');
        $pending = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed'], $proposer, 'Claude'));
        $this->travelTo('2026-11-29 10:00:00');
        Publish::query()->create(['site_id' => $site->id, 'status' => PublishStatus::Success, 'started_at' => now(), 'finished_at' => now()]);
        $this->travelTo('2026-11-29 11:00:00');
        self::assertFalse(QueryBus::execute(new GetPublishOverviewQuery($site->id))->hasUnpublishedChanges, 'a proposal made before the publish and not accepted is no change');

        CommandBus::dispatch(new ApprovePageRevisionCommand($pending->revisionId ?? 0, User::factory()->create(), PageFixtures::hash($pending->revisionId ?? 0)));

        self::assertTrue(QueryBus::execute(new GetPublishOverviewQuery($site->id))->hasUnpublishedChanges);
        $changes = QueryBus::execute(new GetChangesSincePublishQuery($site->id));
        self::assertCount(1, $changes);
        self::assertSame([RevisionSource::Assistant], $changes[0]->sources);
        self::assertSame('Jana Nováková via Claude', $changes[0]->lastAuthor);

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Livewire::test(PublishWebsite::class)
            ->assertSee('Changes since the last publish')
            ->assertSee('Proposed (/about): edited - Assistant (Jana Nováková via Claude), 1 revision');
    }

    public function test_the_publish_page_lists_a_pending_revision_apart_from_the_changes(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $site = Sites::main();
        $page = PageFixtures::page('about', 'About');
        Publish::query()->create(['site_id' => $site->id, 'status' => PublishStatus::Success, 'started_at' => now()->addMinute(), 'finished_at' => now()->addMinute()]);
        $this->travelTo(now()->addHour());
        CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed'], User::factory()->create(['name' => 'Jana']), 'Claude'));

        Livewire::test(PublishWebsite::class)
            ->assertSee('Pending changes')
            ->assertSee('About (/about): Title - Jana via Claude')
            ->assertDontSee('Changes since the last publish')
            ->assertSee('The site is up to date.');
    }

    public function test_a_revision_that_does_not_wait_is_not_accepted_or_rejected(): void
    {
        $page = PageFixtures::page('about', 'About');
        $admin = User::factory()->create();
        $applied = PageRevision::query()->where('page_id', $page->id)->firstOrFail();
        $pending = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed'], $admin));
        CommandBus::dispatch(new RejectPageRevisionCommand($pending->revisionId ?? 0, $admin));

        foreach ([$applied->id, $pending->revisionId ?? 0] as $id) {
            foreach ([new ApprovePageRevisionCommand($id, $admin, PageFixtures::hash($id)), new RejectPageRevisionCommand($id, $admin)] as $command) {
                try {
                    CommandBus::dispatch($command);
                    self::fail('Expected PageRevisionNotRestorable.');
                } catch (PageRevisionNotRestorable $blocked) {
                    self::assertSame('problems.revision.notPending', $blocked->problem->key);
                }
            }
        }

        self::assertSame('About', $page->refresh()->title);
    }

    public function test_rejecting_leaves_the_page_and_records_who_decided(): void
    {
        $page = PageFixtures::page('about', 'About');
        $decider = User::factory()->create();
        $pending = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed'], User::factory()->create(), 'Claude'));
        $updatedAt = $page->refresh()->updated_at;

        $saved = CommandBus::dispatch(new RejectPageRevisionCommand($pending->revisionId ?? 0, $decider));

        self::assertSame($page->id, $saved->pageId);
        self::assertNull($saved->revisionId);
        $revision = PageRevision::query()->findOrFail($pending->revisionId);
        self::assertSame(RevisionStatus::Rejected, $revision->status);
        self::assertSame($decider->id, $revision->decided_by);
        self::assertSame('About', $page->refresh()->title);
        self::assertEquals($updatedAt, $page->updated_at);
        self::assertSame(2, $page->revisions()->count(), 'the rejected proposal stays in the history');
    }

    public function test_a_new_proposal_after_a_rejection_is_a_new_pending_revision(): void
    {
        $page = PageFixtures::page('about', 'About');
        $user = User::factory()->create();
        $first = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'First'], $user));
        CommandBus::dispatch(new RejectPageRevisionCommand($first->revisionId ?? 0, $user));

        $second = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Second'], $user));

        self::assertNotSame($first->revisionId, $second->revisionId);
        self::assertSame(RevisionStatus::Rejected, PageRevision::query()->findOrFail($first->revisionId)->status);
        self::assertSame(RevisionStatus::Pending, PageRevision::query()->findOrFail($second->revisionId)->status);
    }

    public function test_a_proposal_is_not_accepted_for_a_deleted_page_or_a_slug_another_page_took(): void
    {
        $user = User::factory()->create();
        $gone = PageFixtures::page('gone', 'Gone');
        $moved = PageFixtures::page('moved', 'Moved', false);
        $goneProposal = CommandBus::dispatch(new ProposePageRevisionCommand($gone->id, ['title' => 'Proposed'], $user));
        $movedProposal = CommandBus::dispatch(new ProposePageRevisionCommand($moved->id, ['slug' => 'wanted'], $user));
        $gone->delete();
        PageFixtures::page('wanted', 'Wanted');

        foreach ([$goneProposal, $movedProposal] as $proposal) {
            try {
                CommandBus::dispatch(new ApprovePageRevisionCommand($proposal->revisionId ?? 0, $user, PageFixtures::hash($proposal->revisionId ?? 0)));
                self::fail('Expected PageRevisionNotRestorable.');
            } catch (PageRevisionNotRestorable) {
                self::assertSame(RevisionStatus::Pending, PageRevision::query()->findOrFail($proposal->revisionId)->status);
            }
        }

        self::assertSame('moved', $moved->refresh()->slug);
    }

    public function test_a_proposal_that_no_longer_fits_the_catalogue_is_not_accepted(): void
    {
        $user = User::factory()->create();
        $page = PageFixtures::page('about', 'About');
        $pending = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed'], $user));
        // A block type removed from the catalogue since the proposal: simulated by writing the row directly.
        PageRevision::query()->whereKey($pending->revisionId)->update(['blocks' => json_encode([['type' => 'video', 'data' => []]])]);

        try {
            CommandBus::dispatch(new ApprovePageRevisionCommand($pending->revisionId ?? 0, $user, PageFixtures::hash($pending->revisionId ?? 0)));
            self::fail('Expected InvalidPageContent.');
        } catch (InvalidPageContent $invalid) {
            self::assertSame(['problems.blocks.unknownType'], Problems::keys($invalid->problems));
        }

        self::assertSame('About', $page->refresh()->title);
        self::assertSame(RevisionStatus::Pending, PageRevision::query()->findOrFail($pending->revisionId)->status);
    }

    public function test_a_proposal_that_changed_after_it_was_shown_is_not_accepted(): void
    {
        $user = User::factory()->create();
        $page = PageFixtures::page('about', 'About');
        $first = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Looked at'], $user, 'Claude'));
        $seen = PageFixtures::hash($first->revisionId ?? 0);

        // The assistant continues the same pending revision while the person has the old diff open.
        CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Something else', 'blocks' => self::NEW_BLOCKS], $user, 'Claude'));

        try {
            CommandBus::dispatch(new ApprovePageRevisionCommand($first->revisionId ?? 0, $user, $seen));
            self::fail('Expected PageRevisionNotRestorable.');
        } catch (PageRevisionNotRestorable $blocked) {
            self::assertSame('problems.revision.proposalChanged', $blocked->problem->key);
        }

        self::assertSame('About', $page->refresh()->title);
        self::assertSame(RevisionStatus::Pending, PageRevision::query()->findOrFail($first->revisionId)->status);

        // Seeing the new content is accepting it.
        CommandBus::dispatch(new ApprovePageRevisionCommand($first->revisionId ?? 0, $user, PageFixtures::hash($first->revisionId ?? 0)));
        self::assertSame('Something else', $page->refresh()->title);
    }

    public function test_the_same_content_proposed_again_keeps_the_hash(): void
    {
        $user = User::factory()->create();
        $page = PageFixtures::page('about', 'About');
        $first = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed'], $user));
        $hash = PageFixtures::hash($first->revisionId ?? 0);

        CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed'], $user));

        self::assertSame($hash, PageFixtures::hash($first->revisionId ?? 0));
        self::assertNotSame($hash, hash('sha256', 'other'));
    }

    public function test_a_draft_that_takes_the_home_flag_from_a_published_page_is_a_change_of_the_site(): void
    {
        $site = Sites::main();
        $this->travelTo('2026-11-29 08:00:00');
        $home = PageFixtures::page('home', 'Home', home: true);
        $this->travelTo('2026-11-29 09:00:00');
        Publish::query()->create(['site_id' => $site->id, 'status' => PublishStatus::Success, 'started_at' => now(), 'finished_at' => now()]);
        $this->travelTo('2026-11-29 10:00:00');
        self::assertFalse(QueryBus::execute(new GetPublishOverviewQuery($site->id))->hasUnpublishedChanges);

        // An admin saves a draft as the home page: the published home page stops being the home page, the export changes.
        $draft = PageFixtures::page('new-home', 'New home', published: false, home: true);

        self::assertTrue(QueryBus::execute(new GetPublishOverviewQuery($site->id))->hasUnpublishedChanges);
        self::assertFalse($home->isHomeOfASite());
        self::assertTrue($draft->isHomeOfASite());
    }

    public function test_an_assistant_cannot_save_a_page_directly(): void
    {
        $page = PageFixtures::page('about', 'About');

        $this->expectExceptionMessage('never saves a page');
        CommandBus::dispatch(new SavePageCommand($page->id, ['title' => 'Direct'], RevisionSource::Assistant, User::factory()->create()));
    }

    public function test_accepting_what_the_admin_already_wrote_by_hand_is_still_recorded_as_accepted(): void
    {
        $user = User::factory()->create();
        $page = PageFixtures::page('about', 'About');
        $pending = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed'], $user));
        // The admin made the same edit meanwhile.
        CommandBus::dispatch(new SavePageCommand($page->id, ['title' => 'Proposed'], RevisionSource::Admin, $user));

        $saved = CommandBus::dispatch(new ApprovePageRevisionCommand($pending->revisionId ?? 0, $user, PageFixtures::hash($pending->revisionId ?? 0)));

        self::assertSame(RevisionStatus::Applied, PageRevision::query()->findOrFail($saved->revisionId)->status);
        self::assertSame('Proposed', Page::query()->findOrFail($page->id)->title);
    }
}
