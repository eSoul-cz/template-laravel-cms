<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Application\Cms\CmsSettings;
use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\PublishTrigger;
use App\Domain\Cms\RevisionSource;
use App\Domain\CQRS\Cms\CurrentPublish;
use App\Domain\CQRS\Command\Cms\SavePageCommand;
use App\Domain\CQRS\Query\Cms\ExportContentQuery;
use App\Infrastructure\Cms\AutoPublishBurst;
use App\Infrastructure\Cms\AutoPublishSite;
use App\Infrastructure\Cms\PublishNotifications;
use App\Infrastructure\Filament\Pages\PublishWebsite;
use App\Infrastructure\Filament\Resources\Pages\Pages\EditPage;
use App\Infrastructure\Filament\Resources\SharedBlocks\Pages\CreateSharedBlock;
use App\Infrastructure\Filament\Resources\SharedBlocks\Pages\EditSharedBlock;
use App\Infrastructure\Filament\Resources\SiteSettings\Pages\EditSiteSetting;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\Publish;
use App\Infrastructure\Models\SharedBlock;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\SiteSetting;
use App\Infrastructure\Models\User;
use DateTimeInterface;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use LogicException;
use Tests\Support\SampleContent;
use Tests\Support\Sites;
use Tests\TestCase;

/** DEPLOY_SCHEME=auto (ADR-0010 Decision 9): every accepted change publishes its sites once the burst of changes settles. */
final class AutoPublishTest extends TestCase
{
    private const string PUBLISHER = 'http://publisher-example:8787/publishes';

    private Site $site;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        // The burst is measured in seconds: the clock moves only when a test travels.
        $this->freezeTime();
        Storage::fake(PublicMediaStore::MEDIA_DISK);
        config(['cms.deploy_scheme' => 'auto', 'cms.auto_publish.debounce_seconds' => 3, 'cms.auto_publish.max_wait_seconds' => 30]);
        $this->site = SampleContent::create();
        Sites::tokens(SampleContent::SITE_KEY);
        Sites::env(SampleContent::SITE_KEY, ['PUBLISHER_TOKEN' => 'publisher-secret']);
        $this->editor = User::factory()->create(['name' => 'Ada', 'is_admin' => true]);
        $this->actingAs($this->editor);
    }

    public function test_auto_with_jenkins_is_a_configuration_error(): void
    {
        config(['cms.build_trigger' => 'jenkins']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('DEPLOY_SCHEME=auto needs the publisher');

        CmsSettings::deployScheme();
    }

    public function test_a_change_queues_the_publish_of_its_site_after_the_debounce(): void
    {
        Queue::fake([AutoPublishSite::class]);

        $this->edit('About us, edited');

        Queue::assertPushed(AutoPublishSite::class, fn (AutoPublishSite $job): bool => $job->siteId === $this->site->id && $job->delay !== null);
        self::assertSame($this->editor->id, AutoPublishBurst::of($this->site->id)?->userId);
    }

    public function test_the_job_waits_while_the_burst_goes_on_but_not_longer_than_the_longest_wait(): void
    {
        Queue::fake([AutoPublishSite::class]);
        Http::fake([self::PUBLISHER => Http::response(['state' => 'queued'], 202)]);
        $this->edit('Edit 0');

        // An edit every 2 s keeps the burst going: the job waits for the debounce after the last one.
        foreach (range(1, 14) as $edit) {
            $this->travel(2)->seconds();
            $this->edit("Edit {$edit}");
        }

        $job = new AutoPublishSite($this->site->id)->withFakeQueueInteractions();
        $this->runJob($job);
        // The debounce would wait 3 s more, but the longest wait ends in 2 s.
        $job->assertReleased(2);
        self::assertSame(0, Publish::query()->count());

        // 30 s after the first edit it publishes, although the edits go on.
        $this->travel(2)->seconds();
        $this->edit('Edit 15');
        $job = new AutoPublishSite($this->site->id)->withFakeQueueInteractions();
        $this->runJob($job);
        $job->assertNotReleased();

        self::assertSame(1, Publish::query()->count());
    }

    public function test_a_settled_burst_publishes_with_the_trigger_auto_and_the_last_editor(): void
    {
        Queue::fake([AutoPublishSite::class]);
        $this->edit('About us, edited');
        $this->travel(4)->seconds();
        Http::fake([self::PUBLISHER => Http::response(['state' => 'queued'], 202)]);

        $this->runJob(new AutoPublishSite($this->site->id)->withFakeQueueInteractions());

        $publish = Publish::query()->sole();
        self::assertSame([PublishTrigger::Auto, $this->editor->id, PublishStatus::Queued], [$publish->trigger, $publish->user_id, $publish->status]);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::PUBLISHER && $request['trigger'] === 'auto');
        self::assertNull(AutoPublishBurst::of($this->site->id));
    }

    public function test_content_already_live_is_not_published_again(): void
    {
        Queue::fake([AutoPublishSite::class]);
        $hash = QueryBus::execute(new ExportContentQuery($this->site->id))->payload['contentHash'];
        Publish::query()->create(['site_id' => $this->site->id, 'status' => PublishStatus::Success, 'content_hash' => $hash, 'started_at' => now(), 'finished_at' => now()]);
        // A draft changes nothing the export shows.
        CommandBus::dispatch(new SavePageCommand(null, ['title' => 'Idea', 'slug' => 'unpublished-idea', 'is_published' => false, 'blocks' => []], RevisionSource::Admin, $this->editor));
        $this->travel(4)->seconds();
        Http::fake();

        $this->runJob(new AutoPublishSite($this->site->id)->withFakeQueueInteractions());

        Http::assertNothingSent();
        self::assertSame(1, Publish::query()->count());
    }

    public function test_content_reverted_during_a_running_build_is_published_again(): void
    {
        Queue::fake([AutoPublishSite::class]);
        $this->edit('About us, edited');
        $hash = QueryBus::execute(new ExportContentQuery($this->site->id))->payload['contentHash'];
        // The live content is what the page shows now again, while a build of other content (the edit that was reverted) runs.
        Publish::query()->create(['site_id' => $this->site->id, 'status' => PublishStatus::Success, 'content_hash' => $hash, 'started_at' => now()->subMinute(), 'finished_at' => now()->subMinute()]);
        Publish::query()->create(['site_id' => $this->site->id, 'status' => PublishStatus::Running, 'trigger' => PublishTrigger::Auto, 'content_hash' => 'sha256:reverted-edit', 'started_at' => now()]);
        $this->travel(4)->seconds();
        Http::fake([self::PUBLISHER => Http::response(['state' => 'queued'], 202)]);

        $this->runJob(new AutoPublishSite($this->site->id)->withFakeQueueInteractions());

        Http::assertSentCount(1);
        self::assertSame(1, Publish::query()->where('status', PublishStatus::Queued)->where('content_hash', $hash)->count());
    }

    public function test_content_a_running_build_is_already_taking_is_not_published_again(): void
    {
        Queue::fake([AutoPublishSite::class]);
        $this->edit('About us, edited');
        $hash = QueryBus::execute(new ExportContentQuery($this->site->id))->payload['contentHash'];
        Publish::query()->create(['site_id' => $this->site->id, 'status' => PublishStatus::Running, 'trigger' => PublishTrigger::Auto, 'content_hash' => $hash, 'started_at' => now()]);
        $this->travel(4)->seconds();
        Http::fake();

        $this->runJob(new AutoPublishSite($this->site->id)->withFakeQueueInteractions());

        Http::assertNothingSent();
        self::assertNull(AutoPublishBurst::of($this->site->id));
    }

    public function test_the_live_publish_is_the_one_that_finished_last_not_the_one_that_started_last(): void
    {
        // A build started first and finished last; the publisher's start build was recorded in between, as it ran before.
        $auto = Publish::query()->create(['site_id' => $this->site->id, 'status' => PublishStatus::Success, 'trigger' => PublishTrigger::Auto, 'content_hash' => 'sha256:auto', 'started_at' => now(), 'finished_at' => now()->addSeconds(30)]);
        Publish::query()->create(['site_id' => $this->site->id, 'status' => PublishStatus::Success, 'trigger' => PublishTrigger::Start, 'content_hash' => 'sha256:start', 'started_at' => now()->addSeconds(10), 'finished_at' => now()->addSeconds(10)]);

        self::assertSame($auto->id, app(CurrentPublish::class)->lastSuccessful($this->site->id)?->id);
        self::assertSame('sha256:auto', app(CurrentPublish::class)->newestHash($this->site->id));
    }

    public function test_a_change_during_the_job_starts_a_new_burst_from_now(): void
    {
        Queue::fake([AutoPublishSite::class]);
        // A debounce longer than the longest wait: the second edit continues the first burst.
        config(['cms.auto_publish.debounce_seconds' => 60]);
        $this->edit('Edit 0');
        $read = AutoPublishBurst::of($this->site->id);
        self::assertNotNull($read);
        $this->travel(29)->seconds();
        $this->edit('Edit 1');
        $changedAt = now();
        $this->travel(2)->seconds();

        AutoPublishBurst::settle($this->site->id, $read);

        $burst = AutoPublishBurst::of($this->site->id);
        self::assertNotNull($burst);
        self::assertTrue($burst->last->equalTo($changedAt));
        self::assertTrue($burst->first->equalTo(now()));
        // The longest wait of the first burst is over, but the new burst waits for its debounce again.
        self::assertTrue($burst->settling());
    }

    public function test_the_sync_queue_publishes_at_once_and_reports_an_unreachable_publisher_at_once(): void
    {
        Queue::fake([AutoPublishSite::class]);
        $this->edit('About us, edited');
        Http::fake([self::PUBLISHER => Http::response(['state' => 'queued'], 202)]);

        // No time passed: the burst is still settling, but a sync job cannot wait.
        $job = $this->syncJob();
        $this->runJob($job);

        self::assertSame(PublishStatus::Queued, Publish::query()->sole()->status);
        self::assertFalse($this->released($job));

        $other = User::factory()->create(['is_admin' => true]);
        Publish::query()->delete();
        $this->edit('About us, edited again');
        Http::fake([self::PUBLISHER => Http::failedConnection()]);

        $job = $this->syncJob();
        $this->runJob($job);

        self::assertFalse($this->released($job));
        self::assertSame(1, Publish::query()->where('status', PublishStatus::Failed)->count());
        self::assertNull(AutoPublishBurst::of($this->site->id));
        self::assertSame('Publishing Example Site failed', $other->notifications()->sole()->data['title'] ?? null);
    }

    public function test_a_copy_of_the_job_that_cannot_get_the_site_lock_waits_and_a_second_copy_publishes_nothing(): void
    {
        Queue::fake([AutoPublishSite::class]);
        $this->edit('About us, edited');
        $this->travel(4)->seconds();
        Http::fake([self::PUBLISHER => Http::response(['state' => 'queued'], 202)]);

        $lock = Cache::lock("cms.auto_publish.run.{$this->site->id}", 10);
        self::assertTrue($lock->get());
        $blocked = new AutoPublishSite($this->site->id)->withFakeQueueInteractions();
        $this->runJob($blocked);
        $lock->release();

        $blocked->assertReleased(1);
        self::assertSame(0, Publish::query()->count());

        // The copy that did not wait runs, then the one that was released: the burst is gone, one publish was made.
        $this->runJob(new AutoPublishSite($this->site->id)->withFakeQueueInteractions());
        $this->runJob($blocked);

        Http::assertSentCount(1);
        self::assertSame(1, Publish::query()->count());
    }

    public function test_a_rolled_back_change_queues_nothing_and_a_committed_one_queues_after_the_commit(): void
    {
        Queue::fake([AutoPublishSite::class]);

        try {
            DB::transaction(function (): void {
                $this->edit('Rolled back');

                // Nothing is announced, recorded or queued while the change can still be rolled back.
                Queue::assertNothingPushed();
                self::assertNull(AutoPublishBurst::of($this->site->id));

                throw new LogicException('Roll back.');
            });
        } catch (LogicException) {
        }

        Queue::assertNothingPushed();
        self::assertNull(AutoPublishBurst::of($this->site->id));

        DB::transaction(function (): void {
            $this->edit('Committed');
            Queue::assertNothingPushed();
        });

        Queue::assertPushed(AutoPublishSite::class, 1);
        self::assertNotNull(AutoPublishBurst::of($this->site->id));
    }

    public function test_a_debounce_longer_than_the_longest_wait_delays_the_job_by_the_longest_wait(): void
    {
        Queue::fake([AutoPublishSite::class]);
        config(['cms.auto_publish.debounce_seconds' => 60, 'cms.auto_publish.max_wait_seconds' => 20]);

        $this->edit('About us, edited');

        Queue::assertPushed(AutoPublishSite::class, fn (AutoPublishSite $job): bool => $job->delay instanceof DateTimeInterface && now()->diffInSeconds($job->delay) === 20.0);
    }

    public function test_the_wait_for_a_burst_never_goes_past_the_longest_wait(): void
    {
        Queue::fake([AutoPublishSite::class]);
        config(['cms.auto_publish.debounce_seconds' => 10, 'cms.auto_publish.max_wait_seconds' => 12]);
        $this->edit('Edit 0');
        $this->travel(5)->seconds();
        $this->edit('Edit 1');

        // The debounce would wait 10 s more, the longest wait ends 7 s from now.
        $burst = AutoPublishBurst::of($this->site->id);
        self::assertNotNull($burst);
        self::assertSame(7, $burst->secondsToSettle());
    }

    public function test_a_failed_start_counts_on_the_burst_as_it_is_now_and_loses_no_newer_change(): void
    {
        Queue::fake([AutoPublishSite::class]);
        $this->edit('Edit 0');
        $read = AutoPublishBurst::of($this->site->id);
        self::assertNotNull($read);
        $other = User::factory()->create();
        $this->travel(1)->seconds();
        $this->actingAs($other);
        $this->edit('Edit 1');
        $changedAt = now();

        // The job read the burst before the second edit; its failure must not write that snapshot back.
        foreach ([1, 2, 3, 4] as $count) {
            self::assertSame($count, AutoPublishBurst::failedOnce($this->site->id, $read, AutoPublishSite::BACKOFF)?->failures);
        }
        AutoPublishBurst::settle($this->site->id, $read);

        $burst = AutoPublishBurst::of($this->site->id);
        self::assertNotNull($burst);
        self::assertTrue($burst->last->equalTo($changedAt));
        self::assertSame($other->id, $burst->userId);
    }

    public function test_without_a_burst_the_job_publishes_content_the_site_does_not_have(): void
    {
        Queue::fake([AutoPublishSite::class]);
        Cache::flush();
        Http::fake([self::PUBLISHER => Http::response(['state' => 'queued'], 202)]);

        $this->runJob(new AutoPublishSite($this->site->id)->withFakeQueueInteractions());

        $publish = Publish::query()->sole();
        self::assertSame([PublishTrigger::Auto, null, PublishStatus::Queued], [$publish->trigger, $publish->user_id, $publish->status]);

        // The content is on its way now: another job without a burst has nothing to do.
        $this->runJob(new AutoPublishSite($this->site->id)->withFakeQueueInteractions());

        self::assertSame(1, Publish::query()->count());
    }

    public function test_without_a_burst_an_unreachable_publisher_is_tried_again(): void
    {
        Queue::fake([AutoPublishSite::class]);
        Cache::flush();
        Http::fake([self::PUBLISHER => Http::failedConnection()]);

        $job = new AutoPublishSite($this->site->id)->withFakeQueueInteractions();
        $this->runJob($job);

        $job->assertReleased(AutoPublishSite::BACKOFF[0]);
        self::assertSame(1, AutoPublishBurst::of($this->site->id)?->failures);
    }

    public function test_the_same_callback_twice_notifies_once(): void
    {
        $publish = Publish::query()->create(['site_id' => $this->site->id, 'user_id' => $this->editor->id, 'status' => PublishStatus::Running, 'trigger' => PublishTrigger::Auto, 'started_at' => now()]);

        foreach ([1, 2] as $try) {
            $this->withToken(Sites::CALLBACK_TOKEN)->postJson("/cms-api/v1/publishes/{$publish->id}/status", ['result' => 'SUCCESS', 'release' => 'r20261207T120000Z-abc1234'])->assertOk();
        }

        self::assertSame(['Example Site is live'], $this->editor->notifications()->get()->map(static fn ($notification): mixed => $notification->data['title'] ?? null)->all());

        // A different result for the same publish is news again.
        $this->withToken(Sites::CALLBACK_TOKEN)->postJson("/cms-api/v1/publishes/{$publish->id}/status", ['result' => 'FAILURE', 'message' => 'astro build failed'])->assertOk();

        self::assertSame(2, $this->editor->notifications()->count());
    }

    public function test_a_failure_notification_keeps_the_end_of_the_build_message(): void
    {
        $publish = Publish::query()->create(['site_id' => $this->site->id, 'user_id' => $this->editor->id, 'status' => PublishStatus::Running, 'trigger' => PublishTrigger::Auto, 'started_at' => now()]);

        $this->withToken(Sites::CALLBACK_TOKEN)->postJson("/cms-api/v1/publishes/{$publish->id}/status", ['result' => 'FAILURE', 'message' => 'FIRST-LINE ' . str_repeat('x', 800) . ' REAL-ERROR'])->assertOk();

        $body = (string) ($this->editor->notifications()->sole()->data['body'] ?? '');
        self::assertStringContainsString('REAL-ERROR', $body);
        self::assertStringNotContainsString('FIRST-LINE', $body);
    }

    public function test_the_live_release_is_the_newest_release_not_the_last_callback(): void
    {
        // The callbacks of two builds arrived in the reverse order.
        $newer = Publish::query()->create(['site_id' => $this->site->id, 'status' => PublishStatus::Success, 'trigger' => PublishTrigger::Auto, 'release' => 'r20261207T130000Z-bbbbbbb', 'started_at' => now(), 'finished_at' => now()]);
        Publish::query()->create(['site_id' => $this->site->id, 'status' => PublishStatus::Success, 'trigger' => PublishTrigger::Auto, 'release' => 'r20261207T120000Z-aaaaaaa', 'started_at' => now(), 'finished_at' => now()->addSeconds(5)]);

        self::assertSame($newer->id, app(CurrentPublish::class)->lastSuccessful($this->site->id)?->id);

        Livewire::test(PublishWebsite::class)->assertSee('release r20261207T130000Z-bbbbbbb')->assertDontSee('release r20261207T120000Z-aaaaaaa');
    }

    public function test_taking_a_page_offline_says_it_is_publishing(): void
    {
        Queue::fake([AutoPublishSite::class]);
        $page = Page::query()->where('slug', 'about')->sole();

        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
            ->fillForm(['is_published' => false])
            ->call('save')
            ->assertNotified('Saved. Publishing…');

        // Saved again as a draft: nothing a site shows changes.
        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
            ->fillForm(['title' => 'About us, a draft'])
            ->call('save')
            ->assertNotified('Saved');
    }

    public function test_a_shared_block_says_it_is_publishing_only_when_published_pages_use_it(): void
    {
        Queue::fake([AutoPublishSite::class]);
        $used = SharedBlock::query()->where('translation_key', SampleContent::CONTACT_STRIP)->where('locale', 'en')->sole();
        $unused = SharedBlock::query()->create(['locale' => 'en', 'name' => 'Unused', 'blocks' => [['type' => 'text', 'data' => ['body' => 'Nobody shows this.']]]]);

        Livewire::test(EditSharedBlock::class, ['record' => $used->getRouteKey()])->fillForm(['name' => 'Contact strip, edited'])->call('save')->assertNotified('Saved. Publishing…');
        Livewire::test(EditSharedBlock::class, ['record' => $unused->getRouteKey()])->fillForm(['name' => 'Unused, edited'])->call('save')->assertNotified('Saved');
        Livewire::test(CreateSharedBlock::class)
            ->fillForm(['name' => 'Another', 'blocks' => [['type' => 'text', 'data' => ['body' => 'Not on a page yet.']]]])
            ->call('create')
            ->assertNotified('Created');
    }

    public function test_site_settings_say_it_is_publishing_only_when_an_exported_field_changed(): void
    {
        Queue::fake([AutoPublishSite::class]);
        $settings = SiteSetting::query()->where('site_id', $this->site->id)->where('locale', 'en')->sole();

        Livewire::test(EditSiteSetting::class, ['record' => $settings->getRouteKey()])
            ->fillForm(['form_recipients' => 'forms@example.com'])
            ->call('save')
            ->assertNotified('Saved');

        Livewire::test(EditSiteSetting::class, ['record' => $settings->getRouteKey()])
            ->fillForm(['footer_text' => 'Example Site s.r.o., since 2026'])
            ->call('save')
            ->assertNotified('Saved. Publishing…');
    }

    public function test_content_with_export_problems_is_not_published_and_the_editor_is_told(): void
    {
        Queue::fake([AutoPublishSite::class]);
        // The home page taken offline: the site has no home page to publish.
        $home = $this->site->defaultLocale()->value('home_page_id');
        CommandBus::dispatch(new SavePageCommand(is_numeric($home) ? (int) $home : 0, ['is_published' => false], RevisionSource::Admin, $this->editor));
        $this->travel(4)->seconds();
        Http::fake();

        $this->runJob(new AutoPublishSite($this->site->id)->withFakeQueueInteractions());

        Http::assertNothingSent();
        self::assertSame(0, Publish::query()->count());
        self::assertSame('Example Site was not published', $this->editor->notifications()->sole()->data['title'] ?? null);
    }

    public function test_an_unreachable_publisher_is_tried_again_and_then_reported(): void
    {
        Queue::fake([AutoPublishSite::class]);
        $this->edit('About us, edited');
        $other = User::factory()->create(['is_admin' => true]);
        Http::fake([self::PUBLISHER => Http::failedConnection()]);

        foreach (AutoPublishSite::BACKOFF as $delay) {
            $this->travel($delay + 4)->seconds();
            $job = new AutoPublishSite($this->site->id)->withFakeQueueInteractions();
            $this->runJob($job);
            $job->assertReleased($delay);
        }

        $this->travel(301)->seconds();
        $this->runJob(new AutoPublishSite($this->site->id)->withFakeQueueInteractions());

        self::assertSame(4, Publish::query()->where('status', PublishStatus::Failed)->count());
        self::assertNull(AutoPublishBurst::of($this->site->id));
        self::assertSame('Publishing Example Site failed', $other->notifications()->sole()->data['title'] ?? null);
    }

    public function test_the_result_of_a_build_notifies_the_editor_and_a_failure_the_administrators(): void
    {
        $live = Publish::query()->create(['site_id' => $this->site->id, 'user_id' => $this->editor->id, 'status' => PublishStatus::Queued, 'trigger' => PublishTrigger::Auto, 'started_at' => now()]);
        $failed = Publish::query()->create(['site_id' => $this->site->id, 'user_id' => null, 'status' => PublishStatus::Queued, 'trigger' => PublishTrigger::Auto, 'started_at' => now()]);
        $admin = User::factory()->create(['is_admin' => true]);

        $this->withToken(Sites::CALLBACK_TOKEN)->postJson("/cms-api/v1/publishes/{$live->id}/status", ['result' => 'SUCCESS', 'release' => 'r1'])->assertOk();
        $this->withToken(Sites::CALLBACK_TOKEN)->postJson("/cms-api/v1/publishes/{$failed->id}/status", ['result' => 'FAILURE', 'message' => 'astro build failed'])->assertOk();

        // The editor is an administrator too: the live notice of their change, and the failure of the start build.
        self::assertEqualsCanonicalizing(['Example Site is live', 'Publishing Example Site failed'], $this->editor->notifications()->get()->map(static fn ($notification): mixed => $notification->data['title'] ?? null)->all());
        self::assertSame('Publishing Example Site failed', $admin->notifications()->sole()->data['title'] ?? null);
    }

    public function test_the_publisher_reports_its_start_build(): void
    {
        $this->withToken(Sites::CALLBACK_TOKEN)
            ->postJson('/cms-api/v1/publishes', ['trigger' => 'start', 'result' => 'SUCCESS', 'contentHash' => 'sha256:abc', 'release' => 'r20261207T120000Z-abc1234', 'message' => 'Built at start.'])
            ->assertCreated()
            ->assertJsonStructure(['publishId']);
        $this->withToken(Sites::EXPORT_TOKEN)->postJson('/cms-api/v1/publishes', ['trigger' => 'start', 'result' => 'SUCCESS'])->assertUnauthorized();
        $this->withToken(Sites::CALLBACK_TOKEN)->postJson('/cms-api/v1/publishes', ['trigger' => 'manual', 'result' => 'SUCCESS'])->assertUnprocessable();

        $publish = Publish::query()->sole();
        self::assertSame([PublishTrigger::Start, PublishStatus::Success, 'r20261207T120000Z-abc1234', $this->site->id], [$publish->trigger, $publish->status, $publish->release, $publish->site_id]);
    }

    public function test_the_publish_page_shows_the_state_and_offers_only_rebuild_now(): void
    {
        Publish::query()->create(['site_id' => $this->site->id, 'status' => PublishStatus::Success, 'trigger' => PublishTrigger::Auto, 'release' => 'r1', 'started_at' => now(), 'finished_at' => now()]);

        Livewire::test(PublishWebsite::class)
            ->assertActionHidden('publish')
            ->assertActionVisible('rebuild')
            ->assertSee('Live since')
            ->assertSee('release r1');
    }

    public function test_saving_a_published_page_says_it_is_publishing(): void
    {
        Queue::fake([AutoPublishSite::class]);
        $page = Page::query()->where('slug', 'about')->sole();

        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
            ->fillForm(['title' => 'About us, edited'])
            ->call('save')
            ->assertNotified('Saved. Publishing…');
    }

    public function test_a_failure_of_an_older_burst_is_not_counted_on_a_newer_one(): void
    {
        Queue::fake([AutoPublishSite::class]);
        $this->edit('Edit 0');
        $old = AutoPublishBurst::of($this->site->id);
        self::assertNotNull($old);

        // The publisher was slow: the debounce passed and a change started a new burst while the job still worked on the old.
        $this->travel(4)->seconds();
        $this->edit('Edit 1');
        $new = AutoPublishBurst::of($this->site->id);
        self::assertNotNull($new);
        self::assertNotSame($old->id, $new->id);

        self::assertNull(AutoPublishBurst::failedOnce($this->site->id, $old, AutoPublishSite::BACKOFF));
        AutoPublishBurst::settle($this->site->id, $old);

        $burst = AutoPublishBurst::of($this->site->id);
        self::assertNotNull($burst);
        self::assertSame([$new->id, 0, null], [$burst->id, $burst->failures, $burst->nextAttempt]);
        self::assertTrue($burst->first->equalTo($new->first));
        self::assertTrue($burst->settling());
    }

    public function test_a_change_is_never_recorded_without_the_lock_of_the_burst(): void
    {
        Queue::fake([AutoPublishSite::class]);
        Sleep::fake();
        Sleep::syncWithCarbon();
        $key = "cms.auto_publish.lock.{$this->site->id}";

        // A holder that lives longer than the writer waits: nothing is written, the job's export fallback publishes the change.
        $holder = Cache::lock($key, 60);
        self::assertTrue($holder->get());
        AutoPublishBurst::record($this->site->id, $this->editor->id);
        self::assertNull(AutoPublishBurst::of($this->site->id));
        $holder->release();

        // A holder that dies (its lock expires) while the writer waits: the writer gets the lock and records the change.
        $holder = Cache::lock($key, 5);
        self::assertTrue($holder->get());
        AutoPublishBurst::record($this->site->id, $this->editor->id);
        self::assertSame($this->editor->id, AutoPublishBurst::of($this->site->id)?->userId);
    }

    public function test_a_burst_is_never_ended_without_the_lock_of_the_burst(): void
    {
        Queue::fake([AutoPublishSite::class]);
        Sleep::fake();
        Sleep::syncWithCarbon();
        $this->edit('Edit 0');
        $read = AutoPublishBurst::of($this->site->id);

        $holder = Cache::lock("cms.auto_publish.lock.{$this->site->id}", 60);
        self::assertTrue($holder->get());

        try {
            AutoPublishBurst::settle($this->site->id, $read);
            self::fail('Ending the burst without its lock must not be possible.');
        } catch (LockTimeoutException) {
            self::assertNotNull(AutoPublishBurst::of($this->site->id));
            self::assertFalse(AutoPublishBurst::finished($this->site->id));
        }
    }

    public function test_a_copy_of_the_job_queued_for_a_given_up_burst_does_not_start_the_tries_again(): void
    {
        Queue::fake([AutoPublishSite::class]);
        $this->edit('About us, edited');
        $other = User::factory()->create(['is_admin' => true]);
        Http::fake([self::PUBLISHER => Http::failedConnection()]);

        // Each try comes after the pause the previous failure asked for; the fourth failure gives up.
        foreach ([4, 14, 64, 304] as $pause) {
            $this->travel($pause)->seconds();
            $this->runJob(new AutoPublishSite($this->site->id)->withFakeQueueInteractions());
        }

        self::assertNull(AutoPublishBurst::of($this->site->id));
        self::assertSame(4, Publish::query()->count());
        self::assertSame(1, $other->notifications()->count());

        // The copy that was queued with the others finds the burst gone and the content unchanged: it is not a lost burst.
        $copy = new AutoPublishSite($this->site->id)->withFakeQueueInteractions();
        $this->runJob($copy);

        $copy->assertNotReleased();
        self::assertSame(4, Publish::query()->count());
        self::assertSame(1, $other->notifications()->count());
        self::assertNull(AutoPublishBurst::of($this->site->id));

        // A real new change is a new burst, with all its tries.
        $this->edit('About us, edited again');
        $this->travel(4)->seconds();
        $job = new AutoPublishSite($this->site->id)->withFakeQueueInteractions();
        $this->runJob($job);

        self::assertSame(5, Publish::query()->count());
        $job->assertReleased(AutoPublishSite::BACKOFF[0]);
    }

    public function test_every_copy_of_the_job_waits_for_the_pause_after_a_failed_try(): void
    {
        Queue::fake([AutoPublishSite::class]);
        $this->edit('About us, edited');
        $this->travel(4)->seconds();
        Http::fake([self::PUBLISHER => Http::failedConnection()]);

        $first = new AutoPublishSite($this->site->id)->withFakeQueueInteractions();
        $this->runJob($first);
        $first->assertReleased(AutoPublishSite::BACKOFF[0]);
        self::assertSame(1, Publish::query()->count());

        // A second copy that was ready at the same time does not call the publisher before the pause is over.
        $this->travel(3)->seconds();
        $second = new AutoPublishSite($this->site->id)->withFakeQueueInteractions();
        $this->runJob($second);
        $second->assertReleased(AutoPublishSite::BACKOFF[0] - 3);
        self::assertSame(1, Publish::query()->count());

        $this->travel(AutoPublishSite::BACKOFF[0] - 3)->seconds();
        $this->runJob($second);
        self::assertSame(2, Publish::query()->count());
    }

    public function test_a_change_made_during_the_last_failed_try_is_still_published(): void
    {
        Queue::fake([AutoPublishSite::class]);
        // A long debounce keeps the change in the same burst; a short longest wait lets every try run at once.
        config(['cms.auto_publish.debounce_seconds' => 600, 'cms.auto_publish.max_wait_seconds' => 1]);
        $this->edit('About us, edited');
        $admin = User::factory()->create(['is_admin' => true]);
        $tries = 0;
        Http::fake([self::PUBLISHER => function (Request $request) use (&$tries) {
            $tries++;

            if ($tries === 4) {
                // An editor saves while the publisher refuses the last try.
                $this->edit('About us, edited during the last try');
            }

            return $tries <= 4 ? Http::failedConnection()($request) : Http::response(['state' => 'queued'], 202);
        }]);

        foreach ([4, 14, 64, 304] as $pause) {
            $this->travel($pause)->seconds();
            $this->runJob(new AutoPublishSite($this->site->id)->withFakeQueueInteractions());
        }

        self::assertSame(4, $tries);
        self::assertSame(1, $admin->notifications()->count());
        // The change is not ended with the burst that gave up: it is a burst of its own, which its job publishes.
        self::assertNotNull(AutoPublishBurst::of($this->site->id));
        self::assertFalse(AutoPublishBurst::finished($this->site->id));

        $this->travel(2)->seconds();
        $this->runJob(new AutoPublishSite($this->site->id)->withFakeQueueInteractions());

        self::assertSame(5, $tries);
        self::assertSame(PublishStatus::Queued, Publish::query()->latest('id')->firstOrFail()->status);
    }

    public function test_a_queued_job_does_not_expire_before_its_delayed_first_run(): void
    {
        Queue::fake([AutoPublishSite::class]);
        config(['cms.auto_publish.debounce_seconds' => 3600, 'cms.auto_publish.max_wait_seconds' => 7200]);

        $this->edit('About us, edited');

        Queue::assertPushed(AutoPublishSite::class, fn (AutoPublishSite $job): bool => $job->delay instanceof DateTimeInterface
            && $job->retryUntil()->getTimestamp() > $job->delay->getTimestamp() + array_sum(AutoPublishSite::BACKOFF));
    }

    private function edit(string $title, bool $published = true): void
    {
        $page = Page::query()->where('slug', 'about')->sole();
        CommandBus::dispatch(new SavePageCommand($page->id, ['title' => $title, 'is_published' => $published], RevisionSource::Admin, $this->editor));
    }

    private function syncJob(): AutoPublishSite
    {
        $job = new AutoPublishSite($this->site->id);
        $job->setJob(new SyncJob(app(), '{}', 'sync', 'default'));

        return $job;
    }

    private function released(AutoPublishSite $job): bool
    {
        return $job->job?->isReleased() ?? false;
    }

    private function runJob(AutoPublishSite $job): void
    {
        $job->handle(app(CurrentPublish::class), app(PublishNotifications::class));
    }
}
