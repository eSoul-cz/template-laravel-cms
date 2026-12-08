<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\RevisionSource;
use App\Domain\CQRS\Command\Cms\CreateDraftPageCommand;
use App\Domain\CQRS\Command\Cms\ProposePageRevisionCommand;
use App\Domain\CQRS\Command\Cms\SavePageCommand;
use App\Domain\CQRS\Query\Cms\GetChangesSincePublishQuery;
use App\Domain\CQRS\Query\Cms\GetPublishOverviewQuery;
use App\Infrastructure\Filament\Pages\PublishWebsite;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\Publish;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Support\Facades\Cache;
use Tests\Support\PageFixtures;
use Tests\Support\Sites;
use Tests\TestCase;

/** What counts as an unpublished change: only what the export would show differently. Pending revisions and draft pages do not. */
final class UnpublishedChangesTest extends TestCase
{
    private Page $live;

    private int $siteId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-29 08:00:00');
        // The site and its settings count as content of the site: they are older than the publish.
        $this->siteId = Sites::main()->id;
        $this->live = PageFixtures::page('live', 'Live');
        $this->travelTo('2026-11-29 09:00:00');
        Publish::query()->create(['site_id' => $this->siteId, 'status' => PublishStatus::Success, 'started_at' => now(), 'finished_at' => now()]);
        $this->travelTo('2026-11-29 10:00:00');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    public function test_pending_revisions_and_draft_pages_show_no_publish_badge(): void
    {
        CommandBus::dispatch(new ProposePageRevisionCommand($this->live->id, ['title' => 'Proposed'], User::factory()->create(), 'Claude'));
        $draft = CommandBus::dispatch(new CreateDraftPageCommand('Draft', 'draft', null, [], User::factory()->create(), 'Claude'));
        // An admin who works on the draft changes nothing the site shows either.
        CommandBus::dispatch(new SavePageCommand($draft->pageId, ['title' => 'Draft, edited'], RevisionSource::Admin, null));
        Page::query()->findOrFail($draft->pageId)->delete();

        self::assertFalse(QueryBus::execute(new GetPublishOverviewQuery($this->siteId))->hasUnpublishedChanges);
        self::assertNull(PublishWebsite::getNavigationBadge());
        self::assertSame([], QueryBus::execute(new GetChangesSincePublishQuery($this->siteId)));
    }

    public function test_the_estimate_without_a_cache_ignores_them_too(): void
    {
        CommandBus::dispatch(new ProposePageRevisionCommand($this->live->id, ['title' => 'Proposed'], User::factory()->create()));
        CommandBus::dispatch(new CreateDraftPageCommand('Draft', 'draft', null, [], User::factory()->create()));
        Cache::flush();

        self::assertFalse(QueryBus::execute(new GetPublishOverviewQuery($this->siteId))->hasUnpublishedChanges);

        CommandBus::dispatch(new SavePageCommand($this->live->id, ['title' => 'Edited'], RevisionSource::Admin, null));
        Cache::flush();

        self::assertTrue(QueryBus::execute(new GetPublishOverviewQuery($this->siteId))->hasUnpublishedChanges);
    }

    public function test_unpublishing_a_page_that_the_site_shows_is_a_change(): void
    {
        CommandBus::dispatch(new SavePageCommand($this->live->id, ['is_published' => false], RevisionSource::Admin, null));

        self::assertTrue(QueryBus::execute(new GetPublishOverviewQuery($this->siteId))->hasUnpublishedChanges);
        self::assertSame(['live'], array_map(static fn ($change): string => $change->slug, QueryBus::execute(new GetChangesSincePublishQuery($this->siteId))));

        Cache::flush();
        self::assertTrue(QueryBus::execute(new GetPublishOverviewQuery($this->siteId))->hasUnpublishedChanges, 'the estimate knows the page was published before');
    }

    public function test_deleting_a_published_page_is_a_change(): void
    {
        $this->live->delete();

        self::assertTrue(QueryBus::execute(new GetPublishOverviewQuery($this->siteId))->hasUnpublishedChanges);
        self::assertTrue(QueryBus::execute(new GetChangesSincePublishQuery($this->siteId))[0]->deleted);
    }

    public function test_a_change_on_another_site_is_no_change_here(): void
    {
        $other = Sites::create('other');
        PageFixtures::page('elsewhere', 'Elsewhere', site: $other);
        Publish::query()->create(['site_id' => $other->id, 'status' => PublishStatus::Success, 'started_at' => now()->subHour(), 'finished_at' => now()->subHour()]);

        self::assertFalse(QueryBus::execute(new GetPublishOverviewQuery($this->siteId))->hasUnpublishedChanges);
        self::assertTrue(QueryBus::execute(new GetPublishOverviewQuery($other->id))->hasUnpublishedChanges);

        Cache::flush();
        self::assertFalse(QueryBus::execute(new GetPublishOverviewQuery($this->siteId))->hasUnpublishedChanges);
        self::assertTrue(QueryBus::execute(new GetPublishOverviewQuery($other->id))->hasUnpublishedChanges);
    }
}
