<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\RevisionSource;
use App\Domain\Cms\RevisionStatus;
use App\Domain\CQRS\Command\Cms\ProposePageRevisionCommand;
use App\Domain\CQRS\Query\Cms\ExportContentQuery;
use App\Domain\CQRS\Query\Cms\GetChangesSincePublishQuery;
use App\Domain\CQRS\Query\Cms\GetPublishOverviewQuery;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\PageRevision;
use App\Infrastructure\Models\Publish;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PageFixtures;
use Tests\Support\SampleContent;
use Tests\Support\Sites;
use Tests\TestCase;

final class ProposePageRevisionCommandTest extends TestCase
{
    private const array NEW_BLOCKS = [['type' => 'heading', 'data' => ['level' => '2', 'text' => 'New heading']]];

    public function test_a_proposal_is_a_pending_revision_and_the_page_is_not_written(): void
    {
        foreach ([true, false] as $published) {
            $slug = $published ? 'live' : 'unpublished';
            $page = PageFixtures::page($slug, 'Old title', $published);
            $before = $page->only(['title', 'slug', 'description', 'blocks', 'is_published', 'updated_at']);
            $author = User::factory()->create(['name' => 'Jana Nováková']);

            $saved = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'New title', 'blocks' => self::NEW_BLOCKS], $author, 'Claude'));

            self::assertTrue($saved->pending);
            self::assertSame($page->id, $saved->pageId);
            self::assertEquals($before, $page->refresh()->only(['title', 'slug', 'description', 'blocks', 'is_published', 'updated_at']), 'the page is never written by a proposal');

            $revision = PageRevision::query()->findOrFail($saved->revisionId);
            self::assertSame(RevisionStatus::Pending, $revision->status);
            self::assertSame(RevisionSource::Assistant, $revision->source);
            self::assertSame('New title', $revision->title);
            self::assertSame(self::NEW_BLOCKS, $revision->blocks);
            self::assertSame('About Old title', $revision->description, 'what is not sent follows the page');
            self::assertSame($published, $revision->is_published, 'the published state of a proposal is the page\'s, never the assistant\'s');
            self::assertSame('Jana Nováková via Claude', $revision->authorLabel());
        }
    }

    public function test_a_pending_revision_is_not_exported(): void
    {
        Storage::fake(PublicMediaStore::MEDIA_DISK);
        $site = SampleContent::create();
        $before = QueryBus::execute(new ExportContentQuery($site->id))->payload;
        $about = Page::query()->where('slug', 'about')->firstOrFail();

        CommandBus::dispatch(new ProposePageRevisionCommand($about->id, ['title' => 'Proposed title', 'blocks' => self::NEW_BLOCKS], User::factory()->create(), 'Claude'));

        $after = QueryBus::execute(new ExportContentQuery($site->id));
        self::assertSame([], $after->problems);
        self::assertSame($before, $after->payload);
        self::assertStringNotContainsString('Proposed title', (string) json_encode($after->payload));
    }

    public function test_a_pending_revision_is_no_unpublished_change_and_no_change_since_the_publish(): void
    {
        $site = Sites::main();
        $this->travelTo('2026-11-29 08:00:00');
        $page = PageFixtures::page('about', 'About');
        $this->travelTo('2026-11-29 09:00:00');
        Publish::query()->create(['site_id' => $site->id, 'status' => PublishStatus::Success, 'started_at' => now(), 'finished_at' => now()]);
        $this->travelTo('2026-11-29 10:00:00');

        CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed'], User::factory()->create()));

        self::assertFalse(QueryBus::execute(new GetPublishOverviewQuery($site->id))->hasUnpublishedChanges);
        self::assertSame([], QueryBus::execute(new GetChangesSincePublishQuery($site->id)));
    }

    public function test_a_later_proposal_continues_from_the_pending_revision(): void
    {
        $page = PageFixtures::page('about', 'About');
        $first = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'First title'], User::factory()->create(), 'Claude'));
        $second = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['description' => 'Second description'], User::factory()->create(), 'ChatGPT'));

        self::assertSame($first->revisionId, $second->revisionId, 'one pending revision per page');
        self::assertSame(1, PageRevision::query()->where('status', RevisionStatus::Pending)->count());
        $revision = PageRevision::query()->findOrFail($second->revisionId);
        self::assertSame('First title', $revision->title);
        self::assertSame('Second description', $revision->description);
        self::assertSame('ChatGPT', $revision->assistant);
    }

    public function test_a_proposal_equal_to_the_pending_one_changes_nothing(): void
    {
        $page = PageFixtures::page('about', 'About');
        $user = User::factory()->create();
        CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed'], $user));

        $again = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed'], $user));

        self::assertNull($again->revisionId);
        self::assertSame(1, PageRevision::query()->where('page_id', $page->id)->where('status', RevisionStatus::Pending)->count());
    }

    public function test_a_proposal_equal_to_the_live_page_records_nothing_and_withdraws_the_pending_one(): void
    {
        $page = PageFixtures::page('about', 'About');
        $user = User::factory()->create();
        $none = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'About', 'blocks' => PageFixtures::BLOCKS], $user));
        self::assertNull($none->revisionId);
        self::assertFalse($none->pending);
        self::assertSame(1, PageRevision::query()->count(), 'only the revision of the admin save exists');

        $pending = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed'], $user));
        $withdrawn = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'About'], $user));

        self::assertNull($withdrawn->revisionId);
        self::assertSame(RevisionStatus::Rejected, PageRevision::query()->findOrFail($pending->revisionId)->status);
    }

    public function test_the_order_of_keys_inside_a_block_is_not_a_change(): void
    {
        $page = PageFixtures::page('about', 'About', blocks: [['type' => 'heading', 'data' => ['level' => '2', 'text' => 'Title']]]);

        $saved = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['blocks' => [['type' => 'heading', 'data' => ['text' => 'Title', 'level' => '2']]]], User::factory()->create()));

        self::assertNull($saved->revisionId);
    }

    public function test_the_slug_of_an_unpublished_page_may_change_but_not_that_of_a_published_page_or_the_home_page(): void
    {
        $user = User::factory()->create();
        $draft = PageFixtures::page('draft', 'Draft', false);
        $live = PageFixtures::page('live', 'Live');
        $home = PageFixtures::page('home', 'Home', home: true);
        $home->update(['is_published' => false]);

        $saved = CommandBus::dispatch(new ProposePageRevisionCommand($draft->id, ['slug' => 'better-slug'], $user));
        self::assertSame('better-slug', PageRevision::query()->findOrFail($saved->revisionId)->slug);

        foreach ([$live, $home] as $page) {
            try {
                CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['slug' => 'moved'], $user));
                self::fail('Expected InvalidPageContent.');
            } catch (InvalidPageContent $invalid) {
                self::assertSame('problems.proposal.slugLocked', $invalid->problems[0]->key);
            }
        }

        // Sending the slug it already has is no move.
        $same = CommandBus::dispatch(new ProposePageRevisionCommand($live->id, ['slug' => 'live', 'title' => 'Renamed'], $user));
        self::assertSame('live', PageRevision::query()->findOrFail($same->revisionId)->slug);
    }

    public function test_a_slug_that_a_pending_revision_took_before_the_page_went_live_does_not_move_the_live_page(): void
    {
        $user = User::factory()->create();
        $page = PageFixtures::page('draft', 'Draft', false);
        CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['slug' => 'better-slug'], $user));
        $page->update(['is_published' => true]);

        $saved = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Retitled'], $user));

        $revision = PageRevision::query()->findOrFail($saved->revisionId);
        self::assertSame('draft', $revision->slug);
        self::assertSame('Retitled', $revision->title);
    }

    public function test_only_title_slug_description_and_blocks_may_be_proposed(): void
    {
        $page = PageFixtures::page('about', 'About');

        foreach (['is_published', 'is_home', 'sort', 'noindex', 'og_image', 'deleted_at', 'id'] as $key) {
            try {
                CommandBus::dispatch(new ProposePageRevisionCommand($page->id, [$key => true], User::factory()->create()));
                self::fail("Expected {$key} to be refused.");
            } catch (InvalidPageContent $invalid) {
                self::assertSame('problems.proposal.fieldsRefused', $invalid->problems[0]->key);
                self::assertSame($key, $invalid->problems[0]->values['refused']);
            }
        }

        self::assertSame(1, PageRevision::query()->count());
    }

    public function test_content_that_is_not_valid_is_refused_and_the_pending_revision_stays_as_it_was(): void
    {
        $page = PageFixtures::page('about', 'About');
        $user = User::factory()->create();
        $pending = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed'], $user));
        PageFixtures::page('other', 'Other');

        foreach ([
            ['title' => str_repeat('a', 256)],
            ['slug' => 'other'],
            ['description' => str_repeat('a', 301)],
            ['blocks' => [['type' => 'script', 'data' => []]]],
        ] as $changes) {
            try {
                CommandBus::dispatch(new ProposePageRevisionCommand($page->id, $changes, $user));
                self::fail('Expected InvalidPageContent.');
            } catch (InvalidPageContent $invalid) {
                self::assertNotSame([], $invalid->problems);
            }
        }

        $revision = PageRevision::query()->findOrFail($pending->revisionId);
        self::assertSame('Proposed', $revision->title);
        self::assertSame('about', $revision->slug);
    }

    public function test_a_page_that_is_deleted_or_missing_is_not_found(): void
    {
        $page = PageFixtures::page('about', 'About');
        $page->delete();

        $this->expectException(ModelNotFoundException::class);
        CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed'], User::factory()->create()));
    }
}
