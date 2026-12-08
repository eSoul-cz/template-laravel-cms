<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\PublishTrigger;
use App\Domain\Cms\RevisionSource;
use App\Domain\Cms\RollbackRefusal;
use App\Domain\Cms\RollbackRefused;
use App\Domain\CQRS\Cms\CurrentPublish;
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
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\SampleContent;
use Tests\Support\Sites;
use Tests\TestCase;

/** Rolling a site back from the admin (ADR-0010 Decision 7) and the pause of automatic publishing that follows. */
final class RollbackTest extends TestCase
{
    private const string PUBLISHER = 'http://publisher-example:8787';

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
        $this->site = SampleContent::create();
        Sites::tokens(SampleContent::SITE_KEY);
        Sites::env(SampleContent::SITE_KEY, ['PUBLISHER_TOKEN' => 'publisher-secret']);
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

    private function rollBack(): void
    {
        Http::fake([self::PUBLISHER . '/rollbacks' => Http::response(['previous' => self::NEWER, 'current' => self::OLDER])]);
        CommandBus::dispatch(new RollBackSiteCommand($this->admin, $this->site->id, self::OLDER));
    }

    private function build(string $release, string $hash): Publish
    {
        return Publish::query()->create([
            'site_id' => $this->site->id,
            'status' => PublishStatus::Success,
            'trigger' => PublishTrigger::Manual,
            'release' => $release,
            'content_hash' => $hash,
            'started_at' => now(),
            'finished_at' => now(),
        ]);
    }

    private function edit(string $title): void
    {
        $page = Page::query()->where('slug', 'about')->sole();
        CommandBus::dispatch(new SavePageCommand($page->id, ['title' => $title], RevisionSource::Admin, $this->admin));
    }
}
