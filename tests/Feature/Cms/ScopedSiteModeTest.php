<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\RevisionSource;
use App\Domain\Cms\SiteMode;
use App\Domain\CQRS\Cms\CurrentPublish;
use App\Domain\CQRS\Command\Cms\RollBackSiteCommand;
use App\Domain\CQRS\Command\Cms\SavePageCommand;
use App\Infrastructure\Filament\Resources\SharedBlocks\SharedBlockResource;
use App\Infrastructure\Models\FormSubmission;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\SharedBlock;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InSiteMode;
use Tests\Support\PageFixtures;
use Tests\Support\Sites;
use Tests\TestCase;

/**
 * CMS_SITE_MODE=scoped: each site is a tenant of the admin, a page belongs to exactly one site, a member edits only the sites
 * they belong to.
 */
final class ScopedSiteModeTest extends TestCase
{
    use InSiteMode;

    #[Test]
    public function a_member_opens_the_admin_of_their_site_only(): void
    {
        $alpha = Sites::create('alpha');
        $beta = Sites::create('beta');
        $member = User::factory()->create();
        $member->sites()->attach($alpha);

        $this->actingAs($member)->get("/admin/{$alpha->key}/pages")->assertOk();
        $this->actingAs($member)->get("/admin/{$beta->key}/pages")->assertNotFound();
        // Somebody who is neither an administrator nor a member does not get in at all.
        $this->actingAs(User::factory()->create())->get("/admin/{$alpha->key}/pages")->assertForbidden();
    }

    #[Test]
    public function an_administrator_opens_every_site(): void
    {
        $alpha = Sites::create('alpha');
        $beta = Sites::create('beta');
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        $this->actingAs($admin)->get("/admin/{$alpha->key}/pages")->assertOk();
        $this->actingAs($admin)->get("/admin/{$beta->key}/pages")->assertOk();
    }

    #[Test]
    public function the_page_list_of_a_site_shows_its_pages_only(): void
    {
        $alpha = Sites::create('alpha');
        $beta = Sites::create('beta');
        PageFixtures::page('mine', 'Mine page', site: $alpha);
        PageFixtures::page('theirs', 'Their page', site: $beta);
        $member = User::factory()->create();
        $member->sites()->attach($alpha);

        $this->actingAs($member)->get("/admin/{$alpha->key}/pages")->assertOk()->assertSee('Mine page')->assertDontSee('Their page');
        // A page of another site is not found under this site.
        $theirs = Page::query()->where('slug', 'theirs')->sole();
        $this->actingAs($member)->get("/admin/{$alpha->key}/pages/{$theirs->id}/edit")->assertNotFound();
    }

    #[Test]
    public function a_page_belongs_to_exactly_one_site(): void
    {
        $alpha = Sites::create('alpha');
        $beta = Sites::create('beta');

        $this->expectException(InvalidPageContent::class);
        $this->expectExceptionMessage('A page belongs to exactly one site.');

        CommandBus::dispatch(new SavePageCommand(null, [
            'title' => 'Both',
            'slug' => 'both',
            'sites' => [['site_id' => $alpha->id], ['site_id' => $beta->id]],
        ], RevisionSource::Admin, null));
    }

    #[Test]
    public function the_site_mode_check_lists_the_pages_that_block_a_switch(): void
    {
        $alpha = Sites::create('alpha');
        $beta = Sites::create('beta');
        $page = PageFixtures::page('single', 'Single', site: $alpha);
        // Written as the shared mode would have left it.
        $page->sites()->attach($beta->id);

        $this->artisan('cms:site-mode', ['mode' => 'scoped'])
            ->expectsOutputToContain('exactly one site')
            ->assertFailed();

        $page->sites()->detach($beta->id);

        $this->artisan('cms:site-mode', ['mode' => 'scoped'])
            ->expectsOutputToContain('The CMS is in the scoped mode.')
            ->assertSuccessful();
        self::assertSame(1, Page::query()->count());
    }

    #[Test]
    public function a_member_changes_a_shared_block_only_when_they_edit_every_site_that_uses_it(): void
    {
        $alpha = Sites::create('alpha');
        $beta = Sites::create('beta');
        $block = SharedBlock::query()->create(['name' => 'Contact', 'locale' => 'en', 'blocks' => [['type' => 'text', 'data' => ['body' => 'Call us.']]]]);
        $shared = [['type' => 'shared', 'data' => ['shared_block' => $block->translation_key]]];
        PageFixtures::page('contact', 'Contact', blocks: $shared, site: $alpha);
        PageFixtures::page('contact', 'Contact', blocks: $shared, site: $beta);
        $member = User::factory()->create();
        $member->sites()->attach($alpha);

        $this->actingAs($member);
        self::assertFalse(SharedBlockResource::canEdit($block));

        $member->sites()->attach($beta);
        self::assertTrue(SharedBlockResource::canEdit($block));
    }

    #[Test]
    public function a_member_reads_the_form_submissions_of_the_current_site_only(): void
    {
        $alpha = Sites::create('alpha');
        $beta = Sites::create('beta');
        $own = FormSubmission::factory()->create(['site_id' => $alpha->id, 'name' => 'Alpha Sender']);
        $foreign = FormSubmission::factory()->create(['site_id' => $beta->id, 'name' => 'Beta Sender']);
        $member = User::factory()->create();
        $member->sites()->attach([$alpha->id]);

        $this->actingAs($member);
        $this->get("/admin/{$alpha->key}/form-submissions")->assertOk()->assertSee('Alpha Sender')->assertDontSee('Beta Sender');
        $this->get("/admin/{$alpha->key}/form-submissions/{$own->id}")->assertOk();
        $this->get("/admin/{$alpha->key}/form-submissions/{$foreign->id}")->assertNotFound();
        $this->get("/admin/{$beta->key}/form-submissions")->assertNotFound();

        // The member of the other site, the other way round.
        $betaMember = User::factory()->create();
        $betaMember->sites()->attach([$beta->id]);
        $this->actingAs($betaMember);
        $this->get("/admin/{$beta->key}/form-submissions")->assertOk()->assertSee('Beta Sender')->assertDontSee('Alpha Sender');
        $this->get("/admin/{$beta->key}/form-submissions/{$foreign->id}")->assertOk();
        $this->get("/admin/{$beta->key}/form-submissions/{$own->id}")->assertNotFound();
        $this->get("/admin/{$alpha->key}/form-submissions")->assertNotFound();
    }

    #[Test]
    public function a_rollback_pauses_and_shows_only_on_its_own_site(): void
    {
        config(['cms.deploy_scheme' => 'auto']);
        $alpha = Sites::create('alpha');
        $beta = Sites::create('beta');
        Sites::env('alpha', ['PUBLISHER_TOKEN' => 'publisher-secret']);
        Http::fake(['http://publisher-alpha:8787/rollbacks' => Http::response(['previous' => 'r20261208T100000Z-bbbbbbb', 'current' => 'r20261208T090000Z-aaaaaaa'])]);
        $admin = User::factory()->create(['is_admin' => true]);
        $admin->sites()->attach([$alpha->id, $beta->id]);
        $this->actingAs($admin);

        CommandBus::dispatch(new RollBackSiteCommand($admin, $alpha->id, 'r20261208T090000Z-aaaaaaa'));

        self::assertTrue(app(CurrentPublish::class)->autoPublishPaused($alpha->id));
        self::assertFalse(app(CurrentPublish::class)->autoPublishPaused($beta->id));
        $this->get("/admin/{$alpha->key}/pages")->assertOk()->assertSee('r20261208T090000Z-aaaaaaa');
        $this->get("/admin/{$beta->key}/pages")->assertOk()->assertDontSee('r20261208T090000Z-aaaaaaa');
    }

    protected static function siteMode(): SiteMode
    {
        return SiteMode::Scoped;
    }
}
