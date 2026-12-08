<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Domain\Cms\Blocks\BlockCatalogue;
use App\Domain\Cms\RevisionSource;
use App\Domain\Cms\RevisionStatus;
use App\Domain\CQRS\Command\Cms\ApprovePageRevisionCommand;
use App\Domain\CQRS\Command\Cms\CreateDraftPageCommand;
use App\Domain\CQRS\Command\Cms\ProposePageRevisionCommand;
use App\Domain\CQRS\Command\Cms\RejectPageRevisionCommand;
use App\Domain\CQRS\Command\Cms\SavePageCommand;
use App\Domain\CQRS\Query\Cms\GetPageQuery;
use App\Domain\CQRS\Query\Cms\GetPageRevisionQuery;
use App\Domain\CQRS\Query\Cms\GetPendingRevisionsQuery;
use App\Domain\CQRS\Query\Cms\ListBlockTypesQuery;
use App\Domain\CQRS\Query\Cms\ListPageRevisionsQuery;
use App\Domain\CQRS\Query\Cms\ListPagesQuery;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Tests\Support\PageFixtures;
use Tests\Support\Sites;
use Tests\TestCase;

/** The read side the tools of a connector call: pages, one page with its pending revision, revisions, block types, pending revisions. */
final class PageQueriesTest extends TestCase
{
    public function test_list_pages_returns_the_pages_that_are_not_deleted_in_the_order_of_the_admin_table(): void
    {
        $site = Sites::main();
        $second = PageFixtures::page('second', 'Second');
        PageFixtures::page('gone', 'Gone')->delete();
        $draft = CommandBus::dispatch(new CreateDraftPageCommand('Draft', 'draft', null, [], User::factory()->create()));
        PageFixtures::page('first', 'First');
        $second->sites()->updateExistingPivot($site->id, ['sort' => 5]);
        CommandBus::dispatch(new ProposePageRevisionCommand($second->id, ['title' => 'Proposed'], User::factory()->create()));

        $pages = QueryBus::execute(new ListPagesQuery($site->id));

        self::assertSame(['draft', 'first', 'second'], array_map(static fn ($page): string => $page->slug, $pages));
        self::assertSame([false, false, true], array_map(static fn ($page): bool => $page->hasPendingRevision, $pages));
        self::assertSame([false, true, true], array_map(static fn ($page): bool => $page->isPublished, $pages));
        self::assertSame($draft->pageId, $pages[0]->id);
        self::assertFalse($pages[0]->isHome);
        self::assertSame([$site->id], $pages[0]->siteIds);
    }

    public function test_list_pages_of_a_site_leaves_out_the_pages_of_other_sites_and_without_a_site_orders_by_id(): void
    {
        $main = Sites::main();
        $other = Sites::create('other', ['en'], 'https://other.example.com');
        $first = PageFixtures::page('first', 'First', home: true, sort: 3);
        $elsewhere = PageFixtures::page('elsewhere', 'Elsewhere', site: $other);
        $last = PageFixtures::page('last', 'Last');

        $onMain = QueryBus::execute(new ListPagesQuery($main->id));
        $onOther = QueryBus::execute(new ListPagesQuery($other->id));
        $all = QueryBus::execute(new ListPagesQuery());

        self::assertSame(['last', 'first'], array_map(static fn ($page): string => $page->slug, $onMain));
        self::assertSame([false, true], array_map(static fn ($page): bool => $page->isHome, $onMain));
        self::assertSame(['elsewhere'], array_map(static fn ($page): string => $page->slug, $onOther));
        self::assertFalse($onOther[0]->isHome, 'the home page of the site main is no home of the site other');
        self::assertSame([$first->id, $elsewhere->id, $last->id], array_map(static fn ($page): int => $page->id, $all));
        self::assertSame([[$other->id]], array_map(static fn ($page): array => $page->siteIds, $onOther));
    }

    public function test_get_page_returns_the_live_content_and_the_pending_revision(): void
    {
        $author = User::factory()->create(['name' => 'Jana Nováková']);
        $page = PageFixtures::page('about', 'About');
        self::assertNull(QueryBus::execute(new GetPageQuery($page->id))?->pendingRevision);
        CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed', 'description' => 'New'], $author, 'Claude'));

        $detail = QueryBus::execute(new GetPageQuery($page->id));

        self::assertNotNull($detail);
        self::assertSame('About', $detail->title);
        self::assertSame('about', $detail->slug);
        self::assertSame('About About', $detail->description);
        self::assertSame(PageFixtures::BLOCKS, $detail->blocks);
        self::assertTrue($detail->isPublished);
        self::assertFalse($detail->isHome);
        self::assertFalse($detail->noindex);
        self::assertNull($detail->ogImage);
        self::assertNotNull($detail->pendingRevision);
        self::assertSame('Proposed', $detail->pendingRevision->title);
        self::assertSame('New', $detail->pendingRevision->description);
        self::assertSame(['admin.labels.diff.title', 'admin.labels.diff.description'], $detail->pendingRevision->changes);
        self::assertSame('Jana Nováková via Claude', $detail->pendingRevision->author);
        self::assertSame('Claude', $detail->pendingRevision->assistant);
        self::assertSame('About', $detail->pendingRevision->pageTitle);
    }

    public function test_get_page_returns_null_for_a_deleted_or_missing_page(): void
    {
        $page = PageFixtures::page('about', 'About');
        $page->delete();

        self::assertNull(QueryBus::execute(new GetPageQuery($page->id)));
        self::assertNull(QueryBus::execute(new GetPageQuery(999_999)));
    }

    public function test_list_page_revisions_returns_the_newest_first_with_author_status_and_source(): void
    {
        $author = User::factory()->create(['name' => 'Jana Nováková']);
        $decider = User::factory()->create(['name' => 'Petr Admin']);
        $page = PageFixtures::page('about', 'About');
        CommandBus::dispatch(new SavePageCommand($page->id, ['title' => 'Edited'], RevisionSource::Admin, $author));
        $pending = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed'], $author, 'Claude'));
        CommandBus::dispatch(new ApprovePageRevisionCommand($pending->revisionId ?? 0, $decider, PageFixtures::hash($pending->revisionId ?? 0)));
        $rejected = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Rejected title'], $author, 'ChatGPT'));
        CommandBus::dispatch(new RejectPageRevisionCommand($rejected->revisionId ?? 0, $decider));

        $revisions = QueryBus::execute(new ListPageRevisionsQuery($page->id));

        self::assertNotNull($revisions);
        self::assertSame(['Rejected title', 'Proposed', 'Edited', 'About'], array_map(static fn ($revision): string => $revision->title, $revisions));
        self::assertSame([RevisionStatus::Rejected, RevisionStatus::Applied, RevisionStatus::Applied, RevisionStatus::Applied], array_map(static fn ($revision): RevisionStatus => $revision->status, $revisions));
        self::assertSame([RevisionSource::Assistant, RevisionSource::Assistant, RevisionSource::Admin, RevisionSource::Admin], array_map(static fn ($revision): RevisionSource => $revision->source, $revisions));
        self::assertSame(['Jana Nováková via ChatGPT', 'Jana Nováková via Claude', 'Jana Nováková', null], array_map(static fn ($revision): ?string => $revision->author, $revisions));
        self::assertSame('Petr Admin', $revisions[0]->decidedBy);
        self::assertSame(1, $revisions[0]->blockCount);
        self::assertCount(2, QueryBus::execute(new ListPageRevisionsQuery($page->id, 2)) ?? []);
    }

    public function test_list_page_revisions_returns_null_for_a_page_that_is_not_there(): void
    {
        $page = PageFixtures::page('about', 'About');
        $page->delete();

        self::assertNull(QueryBus::execute(new ListPageRevisionsQuery($page->id)));
    }

    public function test_get_page_revision_returns_one_revision_even_of_a_deleted_page(): void
    {
        $page = PageFixtures::page('about', 'About');
        $revisionId = $page->revisions()->firstOrFail()->id;
        $page->delete();

        $revision = QueryBus::execute(new GetPageRevisionQuery($revisionId));

        self::assertNotNull($revision);
        self::assertSame($page->id, $revision->pageId);
        self::assertSame('About', $revision->title);
        self::assertTrue($revision->isPublished);
        self::assertSame(RevisionStatus::Applied, $revision->status);
        self::assertNull(QueryBus::execute(new GetPageRevisionQuery(999_999)));
    }

    public function test_list_block_types_returns_the_catalogue_with_required_and_maximum_lengths(): void
    {
        $catalogue = QueryBus::execute(new ListBlockTypesQuery());

        self::assertInstanceOf(BlockCatalogue::class, $catalogue);
        self::assertSame(['heading', 'text', 'image', 'shared'], array_column($catalogue->describe(), 'type'));

        $fields = array_column($catalogue->describe(), 'fields', 'type');
        self::assertSame([
            ['name' => 'level', 'type' => 'choice', 'required' => true, 'allowedValues' => ['2', '3'], 'default' => '2'],
            ['name' => 'text', 'type' => 'text', 'required' => true, 'maxLength' => 255],
        ], $fields['heading']);
        self::assertSame(BlockCatalogue::BODY_MAX_LENGTH, $fields['text'][0]['maxLength']);
    }

    public function test_get_pending_revisions_lists_the_proposals_that_wait_newest_first(): void
    {
        $user = User::factory()->create(['name' => 'Jana Nováková']);
        $one = PageFixtures::page('one', 'One');
        $two = PageFixtures::page('two', 'Two');
        $gone = PageFixtures::page('gone', 'Gone');
        $rejected = PageFixtures::page('rejected', 'Rejected');
        CommandBus::dispatch(new ProposePageRevisionCommand($one->id, ['title' => 'One proposed'], $user, 'Claude'));
        CommandBus::dispatch(new ProposePageRevisionCommand($two->id, ['blocks' => [['type' => 'text', 'data' => ['body' => 'Changed']]]], $user, 'ChatGPT'));
        CommandBus::dispatch(new ProposePageRevisionCommand($gone->id, ['title' => 'Gone proposed'], $user));
        $reject = CommandBus::dispatch(new ProposePageRevisionCommand($rejected->id, ['title' => 'Nope'], $user));
        CommandBus::dispatch(new RejectPageRevisionCommand($reject->revisionId ?? 0, $user));
        $gone->delete();

        $pending = QueryBus::execute(new GetPendingRevisionsQuery());

        self::assertSame(['Two', 'One'], array_map(static fn ($revision): string => $revision->pageTitle, $pending));
        self::assertSame([['admin.labels.diff.blocks'], ['admin.labels.diff.title']], array_map(static fn ($revision): array => $revision->changes, $pending));
        self::assertSame(['Jana Nováková via ChatGPT', 'Jana Nováková via Claude'], array_map(static fn ($revision): ?string => $revision->author, $pending));
    }
}
