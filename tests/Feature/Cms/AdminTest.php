<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\Cms\PublishStatus;
use App\Infrastructure\Filament\Pages\PublishWebsite;
use App\Infrastructure\Filament\Resources\Pages\Pages\CreatePage;
use App\Infrastructure\Filament\Resources\Pages\Pages\EditPage;
use App\Infrastructure\Filament\Resources\SiteSettings\SiteSettingResource;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\Publish;
use App\Infrastructure\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\PageFixtures;
use Tests\Support\SampleContent;
use Tests\Support\Sites;
use Tests\TestCase;

final class AdminTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(PublicMediaStore::MEDIA_DISK);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    public function test_the_cms_screens_render(): void
    {
        SampleContent::create();
        $home = Page::query()->where('slug', 'home')->firstOrFail();

        $this->get('/admin/pages')->assertOk()->assertSee('About us');
        $this->get('/admin/pages/create')->assertOk();
        $this->get("/admin/pages/{$home->id}/edit")->assertOk();
        $this->get('/admin/publish')->assertOk()->assertSee('unpublished changes');
    }

    public function test_the_settings_list_redirects_to_the_single_record(): void
    {
        $settings = Sites::main()->settingsFor('en');

        $this->get('/admin/site-settings')->assertRedirect("/admin/site-settings/{$settings->id}/edit");
        $this->get("/admin/site-settings/{$settings->id}/edit")->assertOk();
    }

    public function test_the_settings_list_shows_every_site_once_with_its_languages(): void
    {
        Sites::main();
        Sites::create('other', ['en', 'cs']);

        $this->get('/admin/site-settings')->assertOk()->assertSee('Other');
        self::assertSame(['en', 'en'], SiteSettingResource::getEloquentQuery()->pluck('locale')->all());
    }

    public function test_a_page_with_blocks_can_be_created_and_edited(): void
    {
        $site = Sites::main();

        Livewire::test(CreatePage::class)
            ->fillForm([
                'title' => 'Contact',
                'slug' => 'contact',
                'is_published' => true,
                'placement' => ['sort' => 5, 'in_menu' => true, 'is_home' => false],
                'blocks' => [
                    ['type' => 'heading', 'data' => ['level' => '2', 'text' => 'Write to us']],
                    ['type' => 'text', 'data' => ['body' => 'We answer within a day.']],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $page = Page::query()->where('slug', 'contact')->firstOrFail();
        self::assertCount(2, $page->blocks ?? []);
        self::assertSame($site->id, $page->sites()->firstOrFail()->id, 'a new page goes on the only site');
        self::assertSame(5, $page->sites()->firstOrFail()->placementSort());

        Livewire::test(EditPage::class, ['record' => $page->getKey()])
            ->fillForm(['title' => 'Contact us'])
            ->call('save')
            ->assertHasNoFormErrors();

        self::assertSame('Contact us', $page->refresh()->title);
    }

    public function test_an_invalid_slug_is_rejected(): void
    {
        Livewire::test(CreatePage::class)
            ->fillForm(['title' => 'Broken', 'slug' => 'Not A Slug'])
            ->call('create')
            ->assertHasFormErrors(['slug']);
    }

    public function test_the_publish_button_asks_the_publisher_of_the_site(): void
    {
        config(['cms.deploy_scheme' => 'manual']);
        $site = Sites::main();
        PageFixtures::page('home', 'Home', home: true);
        Sites::tokens();
        Sites::env(Sites::KEY, ['PUBLISHER_TOKEN' => 'publisher-secret']);
        Http::fake(['*' => Http::response(['publishId' => 1, 'state' => 'queued'], 202)]);

        Livewire::test(PublishWebsite::class)
            ->callAction('publish')
            ->assertNotified();

        $publish = Publish::query()->firstOrFail();
        self::assertSame(PublishStatus::Queued, $publish->status);
        self::assertSame($site->id, $publish->site_id);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://publisher-main:8787/publishes');
    }

    public function test_a_site_that_is_not_configured_is_not_published(): void
    {
        config(['cms.deploy_scheme' => 'manual']);
        Sites::main();
        PageFixtures::page('home', 'Home', home: true);
        Http::fake();

        Livewire::test(PublishWebsite::class)
            ->assertSee('The site is not configured, set')
            ->callAction('publish')
            ->assertNotified();

        self::assertSame(0, Publish::query()->count());
        Http::assertNothingSent();
    }

    public function test_a_running_publish_is_marked_as_failed_from_the_history(): void
    {
        $publish = Publish::query()->create(['site_id' => Sites::main()->id, 'status' => PublishStatus::Running, 'started_at' => now()]);

        Livewire::test(PublishWebsite::class)
            ->assertTableActionVisible('markFailed', $publish)
            ->callTableAction('markFailed', $publish)
            ->assertNotified();

        self::assertSame(PublishStatus::Failed, $publish->refresh()->status);
    }

    public function test_a_finished_publish_has_no_row_actions(): void
    {
        $publish = Publish::query()->create(['site_id' => Sites::main()->id, 'status' => PublishStatus::Success, 'started_at' => now(), 'finished_at' => now()]);

        Livewire::test(PublishWebsite::class)
            ->assertTableActionHidden('refreshStatus', $publish)
            ->assertTableActionHidden('markFailed', $publish);
    }
}
