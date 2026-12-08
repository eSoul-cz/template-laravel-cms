<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Application\Cms\ContentChanges;
use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\InvalidSharedBlock;
use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\RevisionSource;
use App\Domain\CQRS\Command\Cms\DeleteSharedBlockCommand;
use App\Domain\CQRS\Command\Cms\SavePageCommand;
use App\Domain\CQRS\Command\Cms\SaveSharedBlockCommand;
use App\Domain\CQRS\Query\Cms\ExportContentQuery;
use App\Domain\CQRS\Query\Cms\GetPublishOverviewQuery;
use App\Infrastructure\Filament\Resources\SharedBlocks\Pages\CreateSharedBlock;
use App\Infrastructure\Filament\Resources\SharedBlocks\Pages\EditSharedBlock;
use App\Infrastructure\Filament\Resources\SharedBlocks\RelationManagers\SharedBlockRevisionsRelationManager;
use App\Infrastructure\Models\Publish;
use App\Infrastructure\Models\SharedBlock;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\PageFixtures;
use Tests\Support\SampleContent;
use Tests\Support\Sites;
use Tests\TestCase;

/** Shared blocks (ADR-0011 Decision 6): their writes and history, their use by pages, the export and the admin. */
final class SharedBlockTest extends TestCase
{
    private const array BLOCKS = [['type' => 'text', 'data' => ['body' => 'Call us.']]];

    public function test_a_save_records_a_revision_and_a_save_without_change_does_not(): void
    {
        $id = CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Contact', 'locale' => 'en', 'blocks' => self::BLOCKS], null));
        CommandBus::dispatch(new SaveSharedBlockCommand($id, ['name' => 'Contact', 'blocks' => self::BLOCKS], null));
        CommandBus::dispatch(new SaveSharedBlockCommand($id, ['blocks' => [['type' => 'text', 'data' => ['body' => 'Write to us.']]]], null));

        $block = SharedBlock::query()->findOrFail($id);
        self::assertSame(2, $block->revisions()->count());
        self::assertSame('Write to us.', $block->blocks[0]['data']['body'] ?? null);
    }

    public function test_a_shared_block_cannot_hold_a_shared_block(): void
    {
        $inner = CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Inner', 'locale' => 'en', 'blocks' => self::BLOCKS], null));
        $key = SharedBlock::query()->findOrFail($inner)->translation_key;

        $this->expectException(InvalidSharedBlock::class);
        $this->expectExceptionMessage('Block 1: unknown block type "shared".');

        CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Outer', 'locale' => 'en', 'blocks' => [['type' => 'shared', 'data' => ['shared_block' => $key]]]], null));
    }

    public function test_a_shared_block_has_at_most_one_variant_per_language(): void
    {
        $id = CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Contact', 'locale' => 'en', 'blocks' => self::BLOCKS], null));
        $key = SharedBlock::query()->findOrFail($id)->translation_key;
        CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Kontakt', 'locale' => 'cs', 'translation_key' => $key, 'blocks' => self::BLOCKS], null));

        $this->expectException(InvalidSharedBlock::class);
        $this->expectExceptionMessage('The shared block already has a translation in cs.');

        CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Kontakt 2', 'locale' => 'cs', 'translation_key' => $key, 'blocks' => self::BLOCKS], null));
    }

    public function test_a_page_includes_only_shared_blocks_that_exist(): void
    {
        Sites::main();

        $this->expectException(InvalidPageContent::class);
        $this->expectExceptionMessage('The shared block 00000000-0000-4000-8000-0000000000ff does not exist.');

        CommandBus::dispatch(new SavePageCommand(null, [
            'title' => 'Home',
            'slug' => 'home',
            'blocks' => [['type' => 'shared', 'data' => ['shared_block' => '00000000-0000-4000-8000-0000000000ff']]],
        ], RevisionSource::Admin, null));
    }

    public function test_a_page_includes_a_shared_block_only_with_a_variant_it_can_show(): void
    {
        $site = Sites::create('main', ['en', 'cs']);
        $english = CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Contact', 'locale' => 'en', 'blocks' => self::BLOCKS], null));
        $czechOnly = CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Akce', 'locale' => 'cs', 'blocks' => self::BLOCKS], null));
        $englishKey = SharedBlock::query()->findOrFail($english)->translation_key;
        $czechKey = SharedBlock::query()->findOrFail($czechOnly)->translation_key;

        // A Czech page shows the default-language variant.
        PageFixtures::page('kontakt', 'Kontakt', blocks: [['type' => 'shared', 'data' => ['shared_block' => $englishKey]]], site: $site, locale: 'cs');

        $this->expectException(InvalidPageContent::class);
        $this->expectExceptionMessage("The shared block {$czechKey} has no variant in en or in the default language of the page's sites.");

        PageFixtures::page('offer', 'Offer', blocks: [['type' => 'shared', 'data' => ['shared_block' => $czechKey]]], site: $site);
    }

    public function test_a_shared_block_a_page_needs_is_not_deleted(): void
    {
        $id = CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Contact', 'locale' => 'en', 'blocks' => self::BLOCKS], null));
        $key = SharedBlock::query()->findOrFail($id)->translation_key;
        PageFixtures::page('contact', 'Contact us', blocks: [['type' => 'shared', 'data' => ['shared_block' => $key]]]);

        try {
            CommandBus::dispatch(new DeleteSharedBlockCommand($id));
            self::fail('A shared block in use was deleted.');
        } catch (InvalidSharedBlock $invalid) {
            self::assertNotEmpty($invalid->problems);
        }

        self::assertNull(SharedBlock::query()->findOrFail($id)->deleted_at);
    }

    public function test_a_variant_goes_when_the_default_language_variant_stays(): void
    {
        $site = Sites::create('main', ['en', 'cs']);
        $id = CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Contact', 'locale' => 'en', 'blocks' => self::BLOCKS], null));
        $key = SharedBlock::query()->findOrFail($id)->translation_key;
        $czech = CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Kontakt', 'locale' => 'cs', 'translation_key' => $key, 'blocks' => self::BLOCKS], null));
        PageFixtures::page('kontakt', 'Kontakt', blocks: [['type' => 'shared', 'data' => ['shared_block' => $key]]], site: $site, locale: 'cs');

        CommandBus::dispatch(new DeleteSharedBlockCommand($czech));

        self::assertTrue(SharedBlock::withTrashed()->findOrFail($czech)->trashed());

        // Creating the language again brings the deleted variant back with the new content.
        $again = CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Kontakt znovu', 'locale' => 'cs', 'translation_key' => $key, 'blocks' => self::BLOCKS], null));

        self::assertSame($czech, $again);
        $restored = SharedBlock::query()->findOrFail($czech);
        self::assertSame('Kontakt znovu', $restored->name);
        self::assertSame(2, $restored->revisions()->count());
    }

    public function test_changing_a_shared_block_changes_the_sites_whose_pages_use_it(): void
    {
        $alpha = Sites::create('alpha');
        $beta = Sites::create('beta');
        $id = CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Contact', 'locale' => 'en', 'blocks' => self::BLOCKS], null));
        $key = SharedBlock::query()->findOrFail($id)->translation_key;
        PageFixtures::page('contact', 'Contact', blocks: [['type' => 'shared', 'data' => ['shared_block' => $key]]], site: $alpha);
        PageFixtures::page('about', 'About', site: $beta);
        $this->travel(1)->hours();
        $before = [ContentChanges::cachedAt($alpha->id), ContentChanges::cachedAt($beta->id)];

        CommandBus::dispatch(new SaveSharedBlockCommand($id, ['blocks' => [['type' => 'text', 'data' => ['body' => 'New number.']]]], null));

        self::assertTrue(ContentChanges::cachedAt($alpha->id)?->greaterThan($before[0]));
        self::assertEquals($before[1], ContentChanges::cachedAt($beta->id));

        // Without the cache, the change of the shared block still counts after the last publish.
        Publish::query()->create(['site_id' => $alpha->id, 'status' => PublishStatus::Success, 'started_at' => now(), 'finished_at' => now()]);
        $this->travel(1)->hours();
        CommandBus::dispatch(new SaveSharedBlockCommand($id, ['blocks' => [['type' => 'text', 'data' => ['body' => 'Another number.']]]], null));
        Cache::flush();

        self::assertTrue(QueryBus::execute(new GetPublishOverviewQuery($alpha->id))->hasUnpublishedChanges);
    }

    public function test_the_export_reports_a_shared_block_missing_in_the_language_and_the_default(): void
    {
        Storage::fake(PublicMediaStore::MEDIA_DISK);
        $site = SampleContent::create();
        SharedBlock::query()->where('translation_key', SampleContent::CONTACT_STRIP)->delete();

        $problems = QueryBus::execute(new ExportContentQuery($site->id))->problems;

        self::assertContains('Page "about" (en), block 3: the shared block does not exist in en.', $problems);
        self::assertContains('Page "o-nas" (cs), block 2: the shared block does not exist in cs or en.', $problems);
    }

    public function test_the_admin_creates_and_edits_a_shared_block(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Sites::main();

        Livewire::test(CreateSharedBlock::class)
            ->fillForm(['name' => 'Opening hours', 'blocks' => [['type' => 'text', 'data' => ['body' => 'Mon to Fri.']]]])
            ->call('create')
            ->assertHasNoFormErrors();

        $block = SharedBlock::query()->where('name', 'Opening hours')->sole();
        self::assertSame('en', $block->locale);

        Livewire::test(EditSharedBlock::class, ['record' => $block->getRouteKey()])
            ->fillForm(['name' => 'Opening hours', 'blocks' => [['type' => 'text', 'data' => ['body' => 'Mon to Sat.']]]])
            ->call('save')
            ->assertHasNoFormErrors();

        self::assertSame('Mon to Sat.', $block->refresh()->blocks[0]['data']['body'] ?? null);
        self::assertSame(2, $block->revisions()->count());
        $this->get('/admin/shared-blocks')->assertOk()->assertSee('Opening hours');
    }

    public function test_changing_only_the_language_of_a_page_checks_its_stored_shared_blocks(): void
    {
        $site = Sites::create('main', ['en', 'cs']);
        $czechOnly = CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Akce', 'locale' => 'cs', 'blocks' => self::BLOCKS], null));
        $key = SharedBlock::query()->findOrFail($czechOnly)->translation_key;
        $page = PageFixtures::page('akce', 'Akce', blocks: [['type' => 'shared', 'data' => ['shared_block' => $key]]], site: $site, locale: 'cs');

        try {
            CommandBus::dispatch(new SavePageCommand($page->id, ['locale' => 'en'], RevisionSource::Admin, null));
            self::fail('A page was moved to a language that cannot show its shared block.');
        } catch (InvalidPageContent $invalid) {
            self::assertNotEmpty($invalid->problems);
        }

        self::assertSame('cs', $page->refresh()->locale);
    }

    public function test_changing_only_the_sites_of_a_page_checks_its_stored_shared_blocks(): void
    {
        $english = Sites::create('main', ['en', 'cs']);
        $czech = Sites::create('other', ['cs', 'en']);
        $englishOnly = CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Contact', 'locale' => 'en', 'blocks' => self::BLOCKS], null));
        $key = SharedBlock::query()->findOrFail($englishOnly)->translation_key;
        // The Czech page falls back to the English variant, the default language of its site.
        $page = PageFixtures::page('kontakt', 'Kontakt', blocks: [['type' => 'shared', 'data' => ['shared_block' => $key]]], site: $english, locale: 'cs');

        try {
            CommandBus::dispatch(new SavePageCommand($page->id, ['sites' => [['site_id' => $czech->id]]], RevisionSource::Admin, null));
            self::fail('A page was moved to a site that cannot show its shared block.');
        } catch (InvalidPageContent $invalid) {
            self::assertNotEmpty($invalid->problems);
        }

        self::assertSame([$english->id], $page->refresh()->siteIds());
    }

    public function test_the_last_variant_a_page_needs_is_not_deleted_after_another_variant_was(): void
    {
        $site = Sites::create('main', ['en', 'cs']);
        $id = CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Contact', 'locale' => 'en', 'blocks' => self::BLOCKS], null));
        $key = SharedBlock::query()->findOrFail($id)->translation_key;
        $czech = CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Kontakt', 'locale' => 'cs', 'translation_key' => $key, 'blocks' => self::BLOCKS], null));
        PageFixtures::page('kontakt', 'Kontakt', blocks: [['type' => 'shared', 'data' => ['shared_block' => $key]]], site: $site, locale: 'cs');

        CommandBus::dispatch(new DeleteSharedBlockCommand($id));

        try {
            CommandBus::dispatch(new DeleteSharedBlockCommand($czech));
            self::fail('The last variant of a shared block in use was deleted.');
        } catch (InvalidSharedBlock $invalid) {
            self::assertNotEmpty($invalid->problems);
        }

        self::assertNull(SharedBlock::query()->findOrFail($czech)->deleted_at);
    }

    public function test_a_delete_locks_every_variant_before_it_reads_anything_else(): void
    {
        $id = CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Contact', 'locale' => 'en', 'blocks' => self::BLOCKS], null));
        $key = SharedBlock::query()->findOrFail($id)->translation_key;
        $czech = CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Kontakt', 'locale' => 'cs', 'translation_key' => $key, 'blocks' => self::BLOCKS], null));
        /** @var list<QueryExecuted>|null $inTransaction */
        $inTransaction = null;
        Event::listen(TransactionBeginning::class, static function () use (&$inTransaction): void {
            $inTransaction ??= [];
        });
        DB::listen(static function (QueryExecuted $query) use (&$inTransaction): void {
            if ($inTransaction !== null) {
                $inTransaction[] = $query;
            }
        });

        CommandBus::dispatch(new DeleteSharedBlockCommand($czech));

        // Under REPEATABLE READ the first plain read of a transaction fixes its snapshot: reading anything before the lock of
        // every variant would hide a page saved while the lock was waited for. The lock itself is the first read.
        $first = $inTransaction[0] ?? null;
        self::assertInstanceOf(QueryExecuted::class, $first);
        self::assertStringContainsString('"translation_key" = ?', $first->sql);
        self::assertSame([$key], $first->bindings);
        self::assertNotNull(SharedBlock::withTrashed()->findOrFail($czech)->deleted_at);
    }

    public function test_restoring_a_revision_tells_the_edit_form_to_refresh(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Sites::main();
        $id = CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Hours', 'locale' => 'en', 'blocks' => self::BLOCKS], null));
        CommandBus::dispatch(new SaveSharedBlockCommand($id, ['name' => 'Opening hours', 'blocks' => [['type' => 'text', 'data' => ['body' => 'Mon to Fri.']]]], null));
        $block = SharedBlock::query()->findOrFail($id);
        $first = $block->revisions()->reorder('id')->firstOrFail();

        Livewire::test(SharedBlockRevisionsRelationManager::class, ['ownerRecord' => $block, 'pageClass' => EditSharedBlock::class])
            ->callTableAction('restore', $first)
            ->assertDispatched(EditSharedBlock::REVISION_RESTORED);

        self::assertSame('Hours', $block->refresh()->name);
    }

    public function test_a_save_after_a_restore_keeps_the_restored_revision(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Sites::main();
        $id = CommandBus::dispatch(new SaveSharedBlockCommand(null, ['name' => 'Hours', 'locale' => 'en', 'blocks' => self::BLOCKS], null));
        CommandBus::dispatch(new SaveSharedBlockCommand($id, ['name' => 'Opening hours', 'blocks' => [['type' => 'text', 'data' => ['body' => 'Mon to Fri.']]]], null));
        $block = SharedBlock::query()->findOrFail($id);
        $first = $block->revisions()->reorder('id')->firstOrFail();

        $edit = Livewire::test(EditSharedBlock::class, ['record' => $block->getRouteKey()])
            ->assertSchemaStateSet(['name' => 'Opening hours']);

        // The history is its own component: it restores the stored block, and the open form has to follow.
        Livewire::test(SharedBlockRevisionsRelationManager::class, ['ownerRecord' => $block, 'pageClass' => EditSharedBlock::class])
            ->callTableAction('restore', $first);

        $edit->dispatch(EditSharedBlock::REVISION_RESTORED)
            ->assertSchemaStateSet(['name' => 'Hours'])
            ->call('save')
            ->assertHasNoFormErrors();

        $block->refresh();
        self::assertSame('Hours', $block->name);
        self::assertSame('Call us.', $block->blocks[0]['data']['body'] ?? null);
    }

    public function test_the_admin_creates_a_shared_block_in_the_default_language_of_a_multilingual_site(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Sites::create('main', ['cs', 'en']);

        Livewire::test(CreateSharedBlock::class)
            ->assertSchemaStateSet(['locale' => 'cs'])
            ->fillForm(['name' => 'Otevírací doba', 'blocks' => [['type' => 'text', 'data' => ['body' => 'Po až pá.']]]])
            ->call('create')
            ->assertHasNoFormErrors();

        self::assertSame('cs', SharedBlock::query()->where('name', 'Otevírací doba')->sole()->locale);
    }
}
