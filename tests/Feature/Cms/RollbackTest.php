<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Application\Cms\SitePublishLock;
use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\PublishTrigger;
use App\Domain\Cms\RevisionSource;
use App\Domain\Cms\RollbackRefusal;
use App\Domain\Cms\RollbackRefused;
use App\Domain\CQRS\Cms\CurrentPublish;
use App\Domain\CQRS\Command\Cms\RecordStartPublishCommand;
use App\Domain\CQRS\Command\Cms\ResumeAutoPublishCommand;
use App\Domain\CQRS\Command\Cms\RollBackSiteCommand;
use App\Domain\CQRS\Command\Cms\SavePageCommand;
use App\Infrastructure\Cms\AutoPublishBurst;
use App\Infrastructure\Cms\AutoPublishSite;
use App\Infrastructure\Cms\PublishNotifications;
use App\Infrastructure\Filament\Pages\PublishWebsite;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\Publish;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Tests\Support\PageFixtures;
use Tests\Support\Sites;
use Tests\TestCase;

/** Rolling a site back from the admin (ADR-0010 Decision 7) and the pause of automatic publishing that follows. */
final class RollbackTest extends TestCase
{
    private const string PUBLISHER = 'http://publisher-main:8787';

    private const string OLDER = 'r20261208T090000Z-aaaaaaa';

    private const string NEWER = 'r20261208T100000Z-bbbbbbb';

    private Site $site;

    private User $admin;

    private Publish $older;

    private Publish $newer;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(PublicMediaStore::MEDIA_DISK);
        config(['cms.deploy_scheme' => 'auto']);
        $this->site = Sites::main();
        Sites::tokens();
        Sites::env(Sites::KEY, ['PUBLISHER_TOKEN' => 'publisher-secret']);
        $this->older = $this->build(self::OLDER, 'sha256:older');
        $this->newer = $this->build(self::NEWER, 'sha256:newer');
        $this->admin = User::factory()->create(['name' => 'Ada', 'is_admin' => true]);
        $this->actingAs($this->admin);
    }

    public function test_an_administrator_rolls_the_site_back_to_an_earlier_release(): void
    {
        Http::fake([self::PUBLISHER . '/rollbacks' => Http::response(['previous' => self::NEWER, 'current' => self::OLDER])]);

        Livewire::test(PublishWebsite::class)
            ->assertTableActionHidden('rollBack', $this->newer)
            ->assertTableActionVisible('rollBack', $this->older)
            ->callTableAction('rollBack', $this->older)
            ->assertNotified();

        Http::assertSent(fn (Request $request): bool => $request->url() === self::PUBLISHER . '/rollbacks'
            && $request->method() === 'POST'
            && $request->data() === ['to' => self::OLDER]
            && $request->hasHeader('Authorization', 'Bearer publisher-secret'));
        $rollback = Publish::query()->where('trigger', PublishTrigger::Rollback)->sole();
        self::assertSame(
            [PublishStatus::Success, $this->admin->id, self::OLDER, self::NEWER, 'sha256:older'],
            [$rollback->status, $rollback->user_id, $rollback->release, $rollback->previous_release, $rollback->content_hash],
        );
        self::assertSame(['admin.labels.publish.rolledBack', ['from' => self::NEWER, 'to' => self::OLDER]], [$rollback->message_key, $rollback->message_values]);
        self::assertTrue($this->site->refresh()->auto_publish_paused);
        // The site serves the older build: it is live, the newer one can be rolled back to.
        self::assertSame($this->older->id, app(CurrentPublish::class)->live($this->site->id)?->id);
        Livewire::test(PublishWebsite::class)
            ->assertTableActionHidden('rollBack', $this->older)
            ->assertTableActionVisible('rollBack', $this->newer)
            ->assertTableActionHidden('rollBack', $rollback);
    }

    public function test_only_an_administrator_rolls_a_site_back(): void
    {
        Http::fake();
        $member = User::factory()->create();
        $member->sites()->attach($this->site);
        $this->actingAs($member);

        Livewire::test(PublishWebsite::class)->assertTableActionHidden('rollBack', $this->older);

        try {
            CommandBus::dispatch(new RollBackSiteCommand($member, $this->site->id, self::OLDER));
            self::fail('A member rolled the site back.');
        } catch (AuthorizationException) {
        }

        $this->expectException(AuthorizationException::class);

        try {
            CommandBus::dispatch(new ResumeAutoPublishCommand($member, $this->site->id));
        } finally {
            Http::assertNothingSent();
            self::assertSame(0, Publish::query()->where('trigger', PublishTrigger::Rollback)->count());
        }
    }

    public function test_a_busy_publisher_and_an_unknown_release_are_refused_and_recorded(): void
    {
        Http::fake([self::PUBLISHER . '/rollbacks' => Http::sequence()
            ->push(['message' => 'a build is running'], 409)
            ->push(['message' => 'no such release'], 422)
            ->push(['message' => 'a build is running'], 409)]);

        foreach ([RollbackRefusal::Busy, RollbackRefusal::UnknownRelease] as $expected) {
            try {
                CommandBus::dispatch(new RollBackSiteCommand($this->admin, $this->site->id, self::OLDER));
                self::fail('The refused rollback was taken as done.');
            } catch (RollbackRefused $refused) {
                self::assertSame($expected, $refused->reason);
            }
        }

        // The admin is told, not shown an error page.
        Livewire::test(PublishWebsite::class)->callTableAction('rollBack', $this->older)->assertNotified();

        $attempts = Publish::query()->where('trigger', PublishTrigger::Rollback)->get();
        self::assertCount(3, $attempts);
        self::assertSame([PublishStatus::Failed], $attempts->pluck('status')->unique()->values()->all());
        self::assertSame(self::NEWER, $attempts->first()?->previous_release);
        self::assertFalse($this->site->refresh()->auto_publish_paused);
        self::assertNull(app(CurrentPublish::class)->rollback($this->site->id));
        self::assertSame($this->newer->id, app(CurrentPublish::class)->live($this->site->id)?->id);
    }

    public function test_a_rollback_pauses_automatic_publishing_until_an_administrator_resumes_it(): void
    {
        Queue::fake([AutoPublishSite::class]);
        Http::fake([self::PUBLISHER . '/publishes' => Http::response(['state' => 'queued'], 202)]);
        PageFixtures::page('home', 'Home', home: true);
        // A job that was queued for a change before the rollback finds automatic publishing paused and publishes nothing.
        $this->edit('About us, before the rollback');
        Queue::assertPushed(AutoPublishSite::class, 1);
        $this->rollBack();
        $this->travel(40)->seconds();
        new AutoPublishSite($this->site->id)->withFakeQueueInteractions()->handle(app(CurrentPublish::class), app(PublishNotifications::class));
        Http::assertNotSent(fn (Request $request): bool => $request->url() === self::PUBLISHER . '/publishes');
        self::assertNull(AutoPublishBurst::of($this->site->id));

        // A save while paused is recorded as an unpublished change, but nothing is queued for it.
        $this->edit('About us, while rolled back');
        self::assertNull(AutoPublishBurst::of($this->site->id));

        Livewire::test(PublishWebsite::class)
            ->assertActionVisible('resumePublishing')
            ->callAction('resumePublishing')
            ->assertNotified();

        self::assertFalse($this->site->refresh()->auto_publish_paused);
        $publish = Publish::query()->latest('id')->firstOrFail();
        self::assertSame([PublishTrigger::Manual, PublishStatus::Queued, $this->admin->id], [$publish->trigger, $publish->status, $publish->user_id]);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::PUBLISHER . '/publishes');
        Livewire::test(PublishWebsite::class)->assertActionHidden('resumePublishing');

        // Saves publish themselves again.
        $this->edit('About us, after resuming');
        self::assertNotNull(AutoPublishBurst::of($this->site->id));
    }

    public function test_a_build_after_the_rollback_replaces_it(): void
    {
        config(['cms.deploy_scheme' => 'manual']);
        $this->rollBack();
        $this->get('/admin')->assertOk()->assertSee(self::OLDER)->assertSee('The next publish replaces it');

        $this->build('r20261208T110000Z-ccccccc', 'sha256:current');

        self::assertNull(app(CurrentPublish::class)->rollback($this->site->id));
        self::assertFalse(app(CurrentPublish::class)->autoPublishPaused($this->site->id));
        $this->get('/admin')->assertOk()->assertDontSee(self::OLDER);
    }

    public function test_the_admin_shows_the_rollback_and_the_pause_above_every_page(): void
    {
        $this->get('/admin')->assertOk()->assertDontSee(self::OLDER);

        $this->rollBack();

        $this->get('/admin')->assertOk()->assertSee(self::OLDER)->assertSee('automatic publishing is paused');
        Livewire::test(PublishWebsite::class)->assertSee(self::OLDER)->assertSee('automatic publishing is paused');
    }

    public function test_a_lost_answer_is_a_rollback_when_the_site_serves_the_release(): void
    {
        Http::fake([
            self::PUBLISHER . '/rollbacks' => Http::failedConnection(),
            self::PUBLISHER . '/release' => Http::response(['current' => self::OLDER]),
        ]);

        CommandBus::dispatch(new RollBackSiteCommand($this->admin, $this->site->id, self::OLDER));

        $rollback = Publish::query()->where('trigger', PublishTrigger::Rollback)->sole();
        self::assertSame([PublishStatus::Success, self::OLDER, self::NEWER], [$rollback->status, $rollback->release, $rollback->previous_release]);
        self::assertTrue(app(CurrentPublish::class)->autoPublishPaused($this->site->id));
        Http::assertSent(fn (Request $request): bool => $request->url() === self::PUBLISHER . '/release'
            && $request->method() === 'GET'
            && $request->hasHeader('Authorization', 'Bearer publisher-secret'));
    }

    public function test_a_lost_answer_is_a_failure_when_the_site_still_serves_another_release(): void
    {
        Http::fake([
            self::PUBLISHER . '/rollbacks' => Http::failedConnection(),
            self::PUBLISHER . '/release' => Http::response(['current' => self::NEWER]),
        ]);

        try {
            CommandBus::dispatch(new RollBackSiteCommand($this->admin, $this->site->id, self::OLDER));
            self::fail('A rollback the site does not serve was taken as done.');
        } catch (RollbackRefused $refused) {
            self::assertSame(RollbackRefusal::Failed, $refused->reason);
        }

        $rollback = Publish::query()->where('trigger', PublishTrigger::Rollback)->sole();
        self::assertSame(PublishStatus::Failed, $rollback->status);
        self::assertSame(['admin.labels.publish.rollbackServes', self::NEWER], [$rollback->message_key, $rollback->message_values['release'] ?? null]);
        self::assertFalse($this->site->refresh()->auto_publish_paused);
    }

    public function test_the_record_and_the_pause_are_written_together(): void
    {
        Http::fake([self::PUBLISHER . '/rollbacks' => Http::response(['previous' => self::NEWER, 'current' => self::OLDER])]);
        // The database refuses the pause.
        DB::statement("CREATE TRIGGER refuse_pause BEFORE UPDATE OF auto_publish_paused ON sites BEGIN SELECT RAISE(ABORT, 'refused'); END");

        try {
            CommandBus::dispatch(new RollBackSiteCommand($this->admin, $this->site->id, self::OLDER));
            self::fail('The pause was lost silently.');
        } catch (QueryException) {
        }

        // No rollback in the history that does not hold automatic publishing.
        self::assertSame(0, Publish::query()->where('trigger', PublishTrigger::Rollback)->count());
    }

    public function test_a_rollback_waits_for_an_automatic_publish_that_is_being_started(): void
    {
        Sleep::fake();
        Sleep::syncWithCarbon();
        Http::fake();
        $starting = SitePublishLock::of($this->site->id, 60);
        self::assertTrue($starting->get());

        try {
            CommandBus::dispatch(new RollBackSiteCommand($this->admin, $this->site->id, self::OLDER));
            self::fail('A rollback ran while an automatic publish was being started.');
        } catch (RollbackRefused $refused) {
            self::assertSame(RollbackRefusal::Busy, $refused->reason);
        }

        Http::assertNothingSent();
        $starting->release();

        // While a rollback holds the lock, an automatic publish waits for it instead of starting.
        $rolling = SitePublishLock::of($this->site->id, 60);
        self::assertTrue($rolling->get());
        $job = new AutoPublishSite($this->site->id)->withFakeQueueInteractions();
        $job->handle(app(CurrentPublish::class), app(PublishNotifications::class));
        $job->assertReleased(1);
        Http::assertNothingSent();
    }

    public function test_resume_publishing_resumes_only_the_sites_the_administrator_confirmed(): void
    {
        $this->rollBack();
        $other = Sites::create('other');
        $dialog = Livewire::test(PublishWebsite::class)->mountAction('resumePublishing');

        // Before the dialog is confirmed, a rebuild ends this site's rollback and another site is rolled back.
        Publish::factory()->release('r20261208T110000Z-ccccccc')->create(['site_id' => $this->site->id]);
        Publish::factory()->release('r20261208T080000Z-ddddddd')->create(['site_id' => $other->id]);
        Publish::factory()->release('r20261208T080000Z-ddddddd')->create(['site_id' => $other->id, 'trigger' => PublishTrigger::Rollback]);
        $other->update(['auto_publish_paused' => true]);

        $dialog->callMountedAction();

        self::assertTrue(app(CurrentPublish::class)->autoPublishPaused($other->id));
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/publishes'));
    }

    public function test_a_rollback_after_a_failed_build_shows_the_rolled_back_release(): void
    {
        Publish::factory()->failed()->create(['site_id' => $this->site->id]);

        $this->rollBack();

        Livewire::test(PublishWebsite::class)->assertSee('(rolled back)')->assertDontSee('Failed:');
    }

    public function test_a_resume_while_the_publisher_switches_does_not_lose_the_pause(): void
    {
        // The site is paused from an earlier rollback; an administrator resumes it while another rolls it back again.
        $this->site->update(['auto_publish_paused' => true]);
        Http::fake([self::PUBLISHER . '/rollbacks' => function () {
            Site::query()->whereKey($this->site->id)->update(['auto_publish_paused' => false]);

            return Http::response(['previous' => self::NEWER, 'current' => self::OLDER]);
        }]);

        CommandBus::dispatch(new RollBackSiteCommand($this->admin, $this->site->id, self::OLDER));

        self::assertTrue(app(CurrentPublish::class)->autoPublishPaused($this->site->id));
    }

    public function test_a_rollback_whose_outcome_is_not_known_pauses_automatic_publishing(): void
    {
        Http::fake([
            self::PUBLISHER . '/rollbacks' => Http::failedConnection(),
            self::PUBLISHER . '/release' => Http::response(['message' => 'cannot read current'], 500),
        ]);

        try {
            CommandBus::dispatch(new RollBackSiteCommand($this->admin, $this->site->id, self::OLDER));
            self::fail('A rollback of unknown outcome was taken as done.');
        } catch (RollbackRefused $refused) {
            self::assertSame(RollbackRefusal::Unknown, $refused->reason);
        }

        $rollback = Publish::query()->where('trigger', PublishTrigger::Rollback)->sole();
        self::assertSame(PublishStatus::Unknown, $rollback->status);
        self::assertSame('admin.labels.publish.rollbackUnknown', $rollback->message_key);
        self::assertTrue(app(CurrentPublish::class)->autoPublishPaused($this->site->id));
        // What is live is not known: the newest build stays the one the admin works from.
        self::assertSame($this->newer->id, app(CurrentPublish::class)->live($this->site->id)?->id);
        $this->get('/admin')->assertOk()->assertSee('may run an older release');
    }

    public function test_a_late_start_report_of_the_release_before_the_rollback_does_not_end_it(): void
    {
        $this->rollBack();

        // The publisher sends the start report of the release the site left once more (a retry).
        CommandBus::dispatch(new RecordStartPublishCommand($this->site->id, true, 'sha256:newer', self::NEWER, null));

        self::assertNotNull(app(CurrentPublish::class)->rollback($this->site->id));
        self::assertTrue(app(CurrentPublish::class)->autoPublishPaused($this->site->id));

        // A deploy's start build installs a newer release: that ends the rollback.
        CommandBus::dispatch(new RecordStartPublishCommand($this->site->id, true, 'sha256:deployed', 'r20261208T120000Z-fffffff', null));

        self::assertNull(app(CurrentPublish::class)->rollback($this->site->id));
    }

    public function test_a_publish_started_while_the_rollback_was_recorded_ends_it_once_installed(): void
    {
        // Its row is older than the rollback's, but the build installs a newer release than the one the rollback left.
        $publish = Publish::factory()->create(['site_id' => $this->site->id, 'status' => PublishStatus::Queued, 'finished_at' => null]);
        $this->rollBack();
        self::assertNotNull(app(CurrentPublish::class)->rollback($this->site->id));

        $publish->update(['status' => PublishStatus::Success, 'release' => 'r20261208T110000Z-ccccccc', 'finished_at' => now()]);

        self::assertNull(app(CurrentPublish::class)->rollback($this->site->id));
    }

    public function test_the_banner_shows_a_site_name_as_text(): void
    {
        $this->site->update(['name' => '<script>alert(1)</script>']);
        $this->rollBack();

        $this->get('/admin')->assertOk()
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    private function rollBack(): void
    {
        Http::fake([self::PUBLISHER . '/rollbacks' => Http::response(['previous' => self::NEWER, 'current' => self::OLDER])]);
        CommandBus::dispatch(new RollBackSiteCommand($this->admin, $this->site->id, self::OLDER));
    }

    private function build(string $release, string $hash): Publish
    {
        return Publish::factory()->release($release, $hash)->create(['site_id' => $this->site->id]);
    }

    private function edit(string $title): void
    {
        $page = Page::query()->where('slug', 'home')->sole();
        CommandBus::dispatch(new SavePageCommand($page->id, ['title' => $title], RevisionSource::Admin, $this->admin));
    }
}
