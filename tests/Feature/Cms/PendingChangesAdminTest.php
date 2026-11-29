<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Domain\Cms\RevisionStatus;
use App\Domain\CQRS\Command\Cms\ProposePageRevisionCommand;
use App\Infrastructure\Filament\Pages\PendingChanges;
use App\Infrastructure\Filament\Resources\Pages\Pages\EditPage;
use App\Infrastructure\Filament\Resources\Pages\RelationManagers\RevisionsRelationManager;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\PageRevision;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Livewire\Livewire;
use Tests\Support\PageFixtures;
use Tests\TestCase;

/** The admin side of a proposal: the list of pending changes, the diff, Accept and Reject, in the list and in the page history. */
final class PendingChangesAdminTest extends TestCase
{
    private User $admin;

    private Page $page;

    private PageRevision $pending;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['is_admin' => true, 'name' => 'Petr Admin']);
        $this->actingAs($this->admin);
        $this->page = PageFixtures::page('about', 'About');
        $saved = CommandBus::dispatch(new ProposePageRevisionCommand(
            $this->page->id,
            ['title' => 'About us', 'blocks' => [['type' => 'text', 'data' => ['body' => 'Hello there']]]],
            User::factory()->create(['name' => 'Jana Nováková']),
            'Claude',
        ));
        $this->pending = PageRevision::query()->findOrFail($saved->revisionId);
    }

    public function test_the_page_lists_the_pending_changes_with_the_author_and_a_navigation_badge(): void
    {
        $this->get('/admin/pending-changes')->assertOk();

        Livewire::test(PendingChanges::class)
            ->assertCanSeeTableRecords([$this->pending])
            ->assertSee('Jana Nováková via Claude')
            ->assertSee('Title, Content');

        self::assertSame('1', PendingChanges::getNavigationBadge());
    }

    public function test_the_modal_shows_what_accepting_would_change(): void
    {
        $component = Livewire::test(PendingChanges::class)->mountTableAction('review', $this->pending);

        $action = $component->instance()->getMountedAction();
        self::assertNotNull($action);
        self::assertSame('Proposed changes of "About"', $action->getModalHeading());
        self::assertStringContainsString('Proposed by Jana Nováková via Claude', (string) $action->getModalDescription());

        $content = $action->getModalContent();
        self::assertNotNull($content);
        $html = $content->toHtml();
        self::assertStringContainsString('Title', $html);
        self::assertStringContainsString('- About', $html);
        self::assertStringContainsString('+ About us', $html);
        self::assertStringContainsString('body: Hello there', $html);
        self::assertStringNotContainsString('Slug', $html, 'only what differs is shown');
    }

    public function test_accept_writes_the_page_and_the_change_leaves_the_list(): void
    {
        Livewire::test(PendingChanges::class)
            ->callTableAction('accept', $this->pending, arguments: $this->seen())
            ->assertNotified('The proposal was accepted')
            ->assertCanNotSeeTableRecords([$this->pending]);

        self::assertSame('About us', $this->page->refresh()->title);
        $revision = $this->pending->refresh();
        self::assertSame(RevisionStatus::Applied, $revision->status);
        self::assertSame($this->admin->id, $revision->decided_by);
        self::assertNull(PendingChanges::getNavigationBadge());
    }

    public function test_reject_leaves_the_page_alone(): void
    {
        Livewire::test(PendingChanges::class)
            ->callTableAction('reject', $this->pending)
            ->assertNotified('The proposal was rejected')
            ->assertCanNotSeeTableRecords([$this->pending]);

        self::assertSame('About', $this->page->refresh()->title);
        self::assertSame(RevisionStatus::Rejected, $this->pending->refresh()->status);
        self::assertSame($this->admin->id, $this->pending->decided_by);
    }

    public function test_the_page_history_offers_the_same_decisions_and_no_restore_for_a_pending_revision(): void
    {
        $applied = $this->page->revisions()->where('status', RevisionStatus::Applied)->firstOrFail();

        Livewire::test(RevisionsRelationManager::class, ['ownerRecord' => $this->page, 'pageClass' => EditPage::class])
            ->assertTableActionVisible('accept', $this->pending)
            ->assertTableActionVisible('reject', $this->pending)
            ->assertTableActionVisible('review', $this->pending)
            ->assertTableActionHidden('restore', $this->pending)
            ->assertTableActionHidden('accept', $applied)
            ->assertTableActionHidden('review', $applied)
            ->assertTableActionVisible('restore', $applied)
            ->assertSee('Jana Nováková via Claude')
            ->callTableAction('accept', $this->pending, arguments: $this->seen())
            ->assertNotified('The proposal was accepted');

        self::assertSame('About us', $this->page->refresh()->title);
    }

    public function test_an_accepted_proposal_that_can_no_longer_be_accepted_is_explained(): void
    {
        PageFixtures::page('about-us', 'Taken');
        PageRevision::query()->whereKey($this->pending->id)->update(['slug' => 'about-us']);

        Livewire::test(PendingChanges::class)
            ->callTableAction('accept', $this->pending, arguments: $this->seen())
            ->assertNotified('This proposal cannot be accepted');

        self::assertSame('About', $this->page->refresh()->title);
        self::assertSame(RevisionStatus::Pending, $this->pending->refresh()->status);
    }

    public function test_accepting_names_the_content_the_row_was_rendered_with(): void
    {
        $component = Livewire::test(PendingChanges::class)->assertSeeHtml(PageFixtures::hash($this->pending->id));

        // The assistant changes the proposal while the old row is on the screen: the click carries the old hash.
        $seen = $this->seen();
        CommandBus::dispatch(new ProposePageRevisionCommand($this->page->id, ['title' => 'Changed again'], User::factory()->create(), 'Claude'));

        $component
            ->callTableAction('accept', $this->pending, arguments: $seen)
            ->assertNotified('This proposal cannot be accepted');

        self::assertSame('About', $this->page->refresh()->title);
        self::assertSame(RevisionStatus::Pending, $this->pending->refresh()->status);
    }

    public function test_the_history_shows_the_number_of_blocks_of_each_revision(): void
    {
        Livewire::test(RevisionsRelationManager::class, ['ownerRecord' => $this->page, 'pageClass' => EditPage::class])
            ->assertTableColumnStateSet('blocks', 1, $this->page->revisions()->where('status', RevisionStatus::Applied)->firstOrFail())
            ->assertTableColumnStateSet('blocks', 1, $this->pending);

        $three = PageFixtures::page('three', 'Three', blocks: [PageFixtures::BLOCKS[0], PageFixtures::BLOCKS[0], PageFixtures::BLOCKS[0]]);

        Livewire::test(RevisionsRelationManager::class, ['ownerRecord' => $three, 'pageClass' => EditPage::class])
            ->assertTableColumnStateSet('blocks', 3, $three->revisions()->firstOrFail());
    }

    public function test_saving_a_deleted_page_is_stopped_with_a_message_not_an_error(): void
    {
        $this->page->delete();

        Livewire::test(EditPage::class, ['record' => $this->page->getKey()])
            ->fillForm(['title' => 'Edited while deleted'])
            ->call('save')
            ->assertNotified('This page is deleted');

        self::assertSame('About', Page::withTrashed()->findOrFail($this->page->id)->title);
        self::assertTrue(Page::withTrashed()->findOrFail($this->page->id)->trashed());
    }

    public function test_the_edit_page_and_the_history_render_with_a_pending_revision(): void
    {
        $this->get("/admin/pages/{$this->page->id}/edit")->assertOk();
        $this->get('/admin/publish')->assertOk()->assertSee('Pending changes');
    }

    /** @return array{contentHash: string} what the accept button of the rendered row hands to the action */
    private function seen(): array
    {
        return ['contentHash' => PageFixtures::hash($this->pending->id)];
    }
}
