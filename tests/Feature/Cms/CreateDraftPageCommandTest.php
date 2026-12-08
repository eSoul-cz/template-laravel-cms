<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\RevisionSource;
use App\Domain\Cms\RevisionStatus;
use App\Domain\CQRS\Command\Cms\CreateDraftPageCommand;
use App\Domain\CQRS\Command\Cms\SavePageCommand;
use App\Domain\CQRS\Query\Cms\ExportContentQuery;
use App\Domain\CQRS\Query\Cms\GetChangesSincePublishQuery;
use App\Domain\CQRS\Query\Cms\GetPublishOverviewQuery;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\PageRevision;
use App\Infrastructure\Models\Publish;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PageFixtures;
use Tests\Support\Problems;
use Tests\Support\SampleContent;
use Tests\Support\Sites;
use Tests\TestCase;

final class CreateDraftPageCommandTest extends TestCase
{
    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function invalidContent(): array
    {
        return [
            'blank title' => [['title' => '  '], 'problems.page.titleRequired'],
            'title of 256 characters' => [['title' => str_repeat('a', 256)], 'problems.page.titleTooLong'],
            'slug with capitals' => [['slug' => 'Pricing'], 'problems.page.slugShape'],
            'slug with a double hyphen' => [['slug' => 'a--b'], 'problems.page.slugShape'],
            'slug of 101 characters' => [['slug' => str_repeat('a', 101)], 'problems.page.slugTooLong'],
            'description of 301 characters' => [['description' => str_repeat('a', 301)], 'problems.page.descriptionTooLong'],
            'unknown block type' => [['blocks' => [['type' => 'video', 'data' => []]]], 'problems.blocks.unknownType'],
            'text over its maximum length' => [['blocks' => [['type' => 'text', 'data' => ['body' => str_repeat('a', 20001)]]]], 'problems.blocks.fieldTooLong'],
            'image outside images/' => [['blocks' => [['type' => 'image', 'data' => ['image' => '../.env', 'alt' => 'x']]]], 'problems.blocks.fieldImagePath'],
        ];
    }

    public function test_it_creates_an_unpublished_page_that_is_neither_the_home_page_nor_noindex(): void
    {
        $site = Sites::main();
        $author = User::factory()->create();

        $saved = CommandBus::dispatch(new CreateDraftPageCommand('Pricing', 'pricing', 'Our prices', PageFixtures::BLOCKS, $author, 'Claude'));

        $page = Page::query()->findOrFail($saved->pageId);
        self::assertFalse($page->is_published, 'the table defaults is_published to true, so the command must say false itself');
        self::assertFalse($page->isHomeOfASite());
        self::assertFalse($page->noindex);
        self::assertSame([$site->id], $page->siteIds());
        self::assertSame('en', $page->locale);
        self::assertSame(0, $page->sites->firstOrFail()->pivot->sort);
        self::assertSame('Pricing', $page->title);
        self::assertSame('Our prices', $page->description);
        self::assertSame(PageFixtures::BLOCKS, $page->blocks);
        self::assertFalse($saved->pending);
    }

    public function test_the_draft_goes_on_the_site_it_is_created_for_and_may_reuse_the_slug_of_another_site(): void
    {
        Sites::main();
        $other = Sites::create('other', ['en'], 'https://other.example.com');
        PageFixtures::page('pricing', 'Pricing');

        $saved = CommandBus::dispatch(new CreateDraftPageCommand('Pricing', 'pricing', null, [], User::factory()->create(), null, $other->id));

        self::assertSame([$other->id], Page::query()->findOrFail($saved->pageId)->siteIds());
    }

    public function test_the_first_revision_is_the_page_as_the_user_wrote_it_via_the_assistant(): void
    {
        Sites::main();
        $author = User::factory()->create(['name' => 'Jana Nováková']);

        $saved = CommandBus::dispatch(new CreateDraftPageCommand('Pricing', 'pricing', null, [], $author, 'Claude'));

        $revision = PageRevision::query()->findOrFail($saved->revisionId);
        self::assertSame(RevisionSource::Assistant, $revision->source);
        self::assertSame(RevisionStatus::Applied, $revision->status);
        self::assertSame($author->id, $revision->user_id);
        self::assertSame('Claude', $revision->assistant);
        self::assertFalse($revision->is_published);
        self::assertSame('Jana Nováková via Claude', $revision->authorLabel());
    }

    public function test_without_an_assistant_name_the_author_still_reads_as_an_assistant_change(): void
    {
        Sites::main();
        $author = User::factory()->create(['name' => 'Jana Nováková']);

        $saved = CommandBus::dispatch(new CreateDraftPageCommand('Pricing', 'pricing', null, [], $author));

        self::assertSame('Jana Nováková via an assistant', PageRevision::query()->findOrFail($saved->revisionId)->authorLabel());
    }

    public function test_the_draft_page_is_not_exported(): void
    {
        Storage::fake(PublicMediaStore::MEDIA_DISK);
        $site = SampleContent::create();
        $before = QueryBus::execute(new ExportContentQuery($site->id))->payload;

        CommandBus::dispatch(new CreateDraftPageCommand('Pricing', 'pricing', null, PageFixtures::BLOCKS, User::factory()->create(), null, $site->id));

        $after = QueryBus::execute(new ExportContentQuery($site->id));
        self::assertSame([], $after->problems);
        self::assertSame($before, $after->payload);
        self::assertNotContains('pricing', array_column($after->payload['pages'], 'slug'));
    }

    public function test_a_draft_page_is_no_unpublished_change_and_no_change_since_the_publish(): void
    {
        $this->travelTo('2026-11-29 08:00:00');
        $site = Sites::main();
        PageFixtures::page('about', 'About');
        $this->travelTo('2026-11-29 09:00:00');
        Publish::query()->create(['site_id' => $site->id, 'status' => PublishStatus::Success, 'started_at' => now(), 'finished_at' => now()]);
        $this->travelTo('2026-11-29 10:00:00');

        CommandBus::dispatch(new CreateDraftPageCommand('Pricing', 'pricing', null, PageFixtures::BLOCKS, User::factory()->create()));

        self::assertFalse(QueryBus::execute(new GetPublishOverviewQuery($site->id))->hasUnpublishedChanges);
        self::assertSame([], QueryBus::execute(new GetChangesSincePublishQuery($site->id)));

        // A person who publishes the draft makes the change that counts.
        $this->travelTo('2026-11-29 11:00:00');
        CommandBus::dispatch(new SavePageCommand(Page::query()->where('slug', 'pricing')->firstOrFail()->id, ['is_published' => true], RevisionSource::Admin, null));

        self::assertTrue(QueryBus::execute(new GetPublishOverviewQuery($site->id))->hasUnpublishedChanges);
        $changes = QueryBus::execute(new GetChangesSincePublishQuery($site->id));
        self::assertSame(['pricing'], array_map(static fn ($change): string => $change->slug, $changes));
        self::assertSame([RevisionSource::Admin, RevisionSource::Assistant], $changes[0]->sources);
    }

    /** @param  array<string, mixed>  $overrides */
    #[DataProvider('invalidContent')]
    public function test_content_that_is_not_valid_is_refused_and_nothing_is_stored(array $overrides, string $problem): void
    {
        $arguments = [...['title' => 'Pricing', 'slug' => 'pricing', 'description' => null, 'blocks' => []], ...$overrides];

        try {
            CommandBus::dispatch(new CreateDraftPageCommand($arguments['title'], $arguments['slug'], $arguments['description'], $arguments['blocks'], User::factory()->create()));
            self::fail('Expected InvalidPageContent.');
        } catch (InvalidPageContent $invalid) {
            self::assertContains($problem, Problems::keys($invalid->problems));
        }

        self::assertSame(0, Page::query()->count());
        self::assertSame(0, PageRevision::query()->count());
    }

    public function test_the_slug_of_another_page_or_of_a_deleted_one_is_refused(): void
    {
        Sites::main();
        PageFixtures::page('about', 'About');
        PageFixtures::page('gone', 'Gone')->delete();

        foreach (['about', 'gone'] as $slug) {
            try {
                CommandBus::dispatch(new CreateDraftPageCommand('Other', $slug, null, [], User::factory()->create()));
                self::fail('Expected InvalidPageContent.');
            } catch (InvalidPageContent $invalid) {
                self::assertSame(['problems.page.slugTaken'], Problems::keys($invalid->problems));
                self::assertSame($slug, $invalid->problems[0]->values['slug']);
            }
        }
    }
}
