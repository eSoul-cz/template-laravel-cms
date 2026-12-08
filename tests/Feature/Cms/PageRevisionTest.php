<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\RevisionSource;
use App\Domain\Cms\RevisionStatus;
use App\Domain\CQRS\Command\Cms\SavePageCommand;
use App\Domain\CQRS\Query\Cms\ExportContentQuery;
use App\Infrastructure\Filament\Resources\Pages\Pages\CreatePage;
use App\Infrastructure\Filament\Resources\Pages\Pages\EditPage;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\PageRevision;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\PageFixtures;
use Tests\Support\Problems;
use Tests\Support\SampleContent;
use Tests\Support\Sites;
use Tests\TestCase;

final class PageRevisionTest extends TestCase
{
    private const array BLOCKS = [['type' => 'text', 'data' => ['body' => 'Hello']]];

    public function test_creating_a_page_records_a_revision_with_the_snapshot_and_the_author(): void
    {
        $author = User::factory()->create();

        $saved = CommandBus::dispatch(new SavePageCommand(null, [
            'title' => 'About',
            'slug' => 'about',
            'description' => 'Who we are',
            'noindex' => true,
            'og_image' => null,
            'is_published' => false,
            'blocks' => self::BLOCKS,
        ], RevisionSource::Admin, $author));

        $revision = PageRevision::query()->findOrFail($saved->revisionId);

        self::assertSame($saved->pageId, $revision->page_id);
        self::assertSame(RevisionSource::Admin, $revision->source);
        self::assertSame($author->id, $revision->user_id);
        self::assertSame(RevisionStatus::Applied, $revision->status);
        self::assertNull($revision->assistant);
        self::assertSame('About', $revision->title);
        self::assertSame('about', $revision->slug);
        self::assertSame('Who we are', $revision->description);
        self::assertTrue($revision->noindex);
        self::assertFalse($revision->is_published);
        self::assertSame(self::BLOCKS, $revision->blocks);
        self::assertNotNull($revision->created_at);
    }

    public function test_every_update_adds_a_revision_and_only_sent_attributes_change(): void
    {
        $saved = CommandBus::dispatch(new SavePageCommand(null, ['title' => 'About', 'slug' => 'about', 'description' => 'Keep', 'blocks' => self::BLOCKS], RevisionSource::Admin, null));

        // Not sent: description stays. Sent as null: it is cleared.
        CommandBus::dispatch(new SavePageCommand($saved->pageId, ['title' => 'About us'], RevisionSource::Admin, null));
        $page = Page::query()->findOrFail($saved->pageId);
        self::assertSame('Keep', $page->description);
        self::assertSame(self::BLOCKS, $page->blocks);

        CommandBus::dispatch(new SavePageCommand($saved->pageId, ['description' => null], RevisionSource::System, null));
        self::assertNull($page->refresh()->description);
        self::assertSame(3, $page->revisions()->count());
        self::assertSame([RevisionSource::System, RevisionSource::Admin, RevisionSource::Admin], $page->revisions->map(static fn (PageRevision $revision): RevisionSource => $revision->source)->all());
        self::assertSame('Keep', $page->revisions[1]->description, 'the revision keeps the whole snapshot, not only the sent attributes');
    }

    public function test_blocks_outside_the_catalogue_are_refused_and_nothing_is_stored(): void
    {
        $saved = CommandBus::dispatch(new SavePageCommand(null, ['title' => 'About', 'slug' => 'about', 'blocks' => self::BLOCKS], RevisionSource::Admin, null));

        try {
            CommandBus::dispatch(new SavePageCommand($saved->pageId, ['title' => 'Changed', 'blocks' => [['type' => 'script', 'data' => ['src' => 'x.js']]]], RevisionSource::Admin, null));
            self::fail('Expected InvalidPageContent.');
        } catch (InvalidPageContent $invalid) {
            self::assertSame(['problems.blocks.unknownType'], Problems::keys($invalid->problems));
            self::assertSame('problems.where.block', Problems::place($invalid->problems[0]));
        }

        self::assertSame('About', Page::query()->findOrFail($saved->pageId)->title);
        self::assertSame(1, PageRevision::query()->count());

        $this->expectException(InvalidPageContent::class);
        CommandBus::dispatch(new SavePageCommand(null, ['title' => 'New', 'slug' => 'new', 'blocks' => [['type' => 'text', 'data' => ['body' => '']]]], RevisionSource::Admin, null));
    }

    public function test_the_content_is_checked_for_every_caller(): void
    {
        PageFixtures::page('taken', 'Taken');
        $saved = CommandBus::dispatch(new SavePageCommand(null, ['title' => 'About', 'slug' => 'about'], RevisionSource::Admin, null));

        foreach ([
            [null, ['title' => 'No slug'], 'problems.page.slugRequired'],
            [null, ['slug' => 'no-title'], 'problems.page.titleRequired'],
            [null, ['title' => 'Dup', 'slug' => 'taken'], 'problems.page.slugTaken'],
            [$saved->pageId, ['slug' => 'taken'], 'problems.page.slugTaken'],
            [$saved->pageId, ['slug' => 'Not A Slug'], 'problems.page.slugShape'],
            [$saved->pageId, ['title' => str_repeat('a', 256)], 'problems.page.titleTooLong'],
            [$saved->pageId, ['description' => str_repeat('a', 301)], 'problems.page.descriptionTooLong'],
            [$saved->pageId, ['og_image' => str_repeat('a', 256)], 'problems.page.ogImageTooLong'],
        ] as [$pageId, $attributes, $problem]) {
            try {
                CommandBus::dispatch(new SavePageCommand($pageId, $attributes, RevisionSource::Admin, null));
                self::fail("Expected the problem: {$problem}");
            } catch (InvalidPageContent $invalid) {
                self::assertContains($problem, Problems::keys($invalid->problems));
            }
        }

        // The slug a page already has is not "used by another page".
        self::assertNull(CommandBus::dispatch(new SavePageCommand($saved->pageId, ['slug' => 'about'], RevisionSource::Admin, null))->revisionId);
    }

    public function test_a_slug_is_unique_per_site_and_language_only(): void
    {
        $main = Sites::main();
        $other = Sites::create('other', ['en', 'cs'], 'https://other.example.com');
        PageFixtures::page('about', 'About');

        // Another site, the same language: free. The same site and another language: free.
        $elsewhere = CommandBus::dispatch(new SavePageCommand(null, ['title' => 'About', 'slug' => 'about', 'sites' => [['site_id' => $other->id]]], RevisionSource::Admin, null));
        $czech = CommandBus::dispatch(new SavePageCommand(null, ['title' => 'O nás', 'slug' => 'about', 'locale' => 'cs', 'sites' => [['site_id' => $other->id]]], RevisionSource::Admin, null));

        self::assertSame([$other->id], Page::query()->findOrFail($elsewhere->pageId)->siteIds());
        self::assertSame('cs', Page::query()->findOrFail($czech->pageId)->locale);

        // The same site and language: taken, and a page that moves onto the site is checked against it too.
        foreach ([$main, $other] as $site) {
            try {
                CommandBus::dispatch(new SavePageCommand(null, ['title' => 'Dup', 'slug' => 'about', 'sites' => [['site_id' => $site->id]]], RevisionSource::Admin, null));
                self::fail('Expected InvalidPageContent.');
            } catch (InvalidPageContent $invalid) {
                self::assertSame(['problems.page.slugTaken'], Problems::keys($invalid->problems));
            }
        }

        $movable = PageFixtures::page('movable', 'Movable', site: $other);
        $this->expectException(InvalidPageContent::class);
        CommandBus::dispatch(new SavePageCommand($movable->id, ['slug' => 'about', 'sites' => [['site_id' => $main->id]]], RevisionSource::Admin, null));
    }

    public function test_a_page_that_was_not_created_has_no_revision(): void
    {
        try {
            CommandBus::dispatch(new SavePageCommand(null, ['title' => 'New', 'slug' => 'new', 'blocks' => [['type' => 'video', 'data' => []]]], RevisionSource::Admin, null));
        } catch (InvalidPageContent) {
        }

        self::assertSame(0, Page::query()->count());
        self::assertSame(0, PageRevision::query()->count());
    }

    public function test_the_stored_blocks_are_a_plain_list(): void
    {
        $saved = CommandBus::dispatch(new SavePageCommand(null, ['title' => 'About', 'slug' => 'about', 'blocks' => ['9b2c' => self::BLOCKS[0]]], RevisionSource::Admin, null));

        self::assertSame(self::BLOCKS, Page::query()->findOrFail($saved->pageId)->blocks);
    }

    public function test_the_admin_forms_record_revisions_from_the_admin(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin);

        Livewire::test(CreatePage::class)
            ->fillForm(['title' => 'Contact', 'slug' => 'contact', 'blocks' => self::BLOCKS])
            ->call('create')
            ->assertHasNoFormErrors();
        $page = Page::query()->where('slug', 'contact')->firstOrFail();

        Livewire::test(EditPage::class, ['record' => $page->getKey()])
            ->fillForm(['title' => 'Contact us'])
            ->call('save')
            ->assertHasNoFormErrors();

        $revisions = $page->revisions()->get();
        self::assertCount(2, $revisions);
        self::assertSame(['Contact us', 'Contact'], $revisions->pluck('title')->all());

        foreach ($revisions as $revision) {
            self::assertSame(RevisionSource::Admin, $revision->source);
            self::assertSame($admin->id, $revision->user_id);
        }
    }

    public function test_a_deleted_page_keeps_its_revisions_and_is_not_exported(): void
    {
        Storage::fake(PublicMediaStore::MEDIA_DISK);
        $site = SampleContent::create();
        $about = Page::query()->where('slug', 'about')->firstOrFail();
        $exported = static fn (): array => array_map(static fn (array $page): string => $page['locale'] . ':' . $page['slug'], QueryBus::execute(new ExportContentQuery($site->id))->payload['pages']);
        $before = $exported();
        self::assertContains('en:about', $before);
        CommandBus::dispatch(new SavePageCommand($about->id, ['title' => 'About us (edited)'], RevisionSource::Admin, null));

        $about->delete();

        self::assertTrue($about->refresh()->trashed());
        self::assertNull(Page::query()->where('slug', 'about')->first());
        self::assertSame(1, PageRevision::query()->where('page_id', $about->id)->count());
        self::assertSame(array_values(array_diff($before, ['en:about'])), $exported());
    }
}
