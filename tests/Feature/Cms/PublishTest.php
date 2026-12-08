<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Application\Cms\PublishFinished;
use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\Cms\PublishBlocked;
use App\Domain\Cms\PublishStatus;
use App\Domain\CQRS\Command\Cms\FinishPublishCommand;
use App\Domain\CQRS\Command\Cms\MarkPublishFailedCommand;
use App\Domain\CQRS\Command\Cms\RefreshPublishCommand;
use App\Domain\CQRS\Command\Cms\StartPublishCommand;
use App\Domain\CQRS\Query\Cms\GetPublishOverviewQuery;
use App\Infrastructure\Models\Publish;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PageFixtures;
use Tests\Support\Problems;
use Tests\Support\SampleContent;
use Tests\Support\Sites;
use Tests\TestCase;

/** Publishing with CMS_BUILD_TRIGGER=jenkins, and what both triggers share (timeouts, results, change tracking). */
final class PublishTest extends TestCase
{
    private const string JOB = 'https://jenkins.example.com/job/site';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cms.build_trigger' => 'jenkins',
            'cms.deploy_scheme' => 'manual',
            'cms.jenkins.user' => 'robot',
            'cms.jenkins.api_token' => 'token',
            'cms.publish_timeout_minutes' => 30,
        ]);
        Storage::fake(PublicMediaStore::MEDIA_DISK);
    }

    public function test_publish_triggers_the_job_with_the_publish_id(): void
    {
        $site = $this->configuredSite();
        Http::fake([self::JOB . '/buildWithParameters' => Http::response('', 201, ['Location' => 'http://internal:8080/queue/item/42/'])]);

        $publish = CommandBus::dispatch(new StartPublishCommand(User::factory()->create(), $site->id));

        self::assertSame(PublishStatus::Queued, $publish->status);
        self::assertSame('https://jenkins.example.com/queue/item/42', $publish->buildRef);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::JOB . '/buildWithParameters'
            && $request['CMS_PUBLISH_ID'] === (string) $publish->id
            && $request->hasHeader('Authorization'));
    }

    public function test_publish_is_blocked_while_another_one_runs(): void
    {
        $site = $this->configuredSite();
        Publish::query()->create(['site_id' => $site->id, 'status' => PublishStatus::Running, 'started_at' => now()]);

        try {
            CommandBus::dispatch(new StartPublishCommand(User::factory()->create(), $site->id));
            self::fail('Expected PublishBlocked.');
        } catch (PublishBlocked $blocked) {
            self::assertSame(['problems.publish.alreadyRunning'], Problems::keys($blocked->problems));
        }
    }

    public function test_a_running_publish_of_another_site_does_not_block(): void
    {
        $site = $this->configuredSite();
        $other = Sites::create('other');
        Publish::query()->create(['site_id' => $other->id, 'status' => PublishStatus::Running, 'started_at' => now()]);
        Http::fake([self::JOB . '/buildWithParameters' => Http::response('', 201, ['Location' => 'https://jenkins.example.com/queue/item/43/'])]);

        $publish = CommandBus::dispatch(new StartPublishCommand(User::factory()->create(), $site->id));

        self::assertSame(PublishStatus::Queued, $publish->status);
        self::assertSame($site->id, Publish::query()->findOrFail($publish->id)->site_id);
    }

    public function test_each_site_is_built_by_its_own_job(): void
    {
        $this->configuredSite();
        $other = Sites::create('other');
        PageFixtures::page('home', 'Other home', home: true, site: $other);
        Sites::tokens('other');
        Sites::env('other', ['JENKINS_JOB_URL' => 'https://jenkins.example.com/job/other']);
        Http::fake(['*' => Http::response('', 201, ['Location' => 'https://jenkins.example.com/queue/item/44/'])]);

        CommandBus::dispatch(new StartPublishCommand(User::factory()->create(), $other->id));

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://jenkins.example.com/job/other/buildWithParameters');
        Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), self::JOB));
    }

    public function test_publish_is_blocked_without_jenkins_configuration(): void
    {
        $site = $this->configuredSite();
        Sites::env(SampleContent::SITE_KEY, ['JENKINS_JOB_URL' => null]);

        try {
            CommandBus::dispatch(new StartPublishCommand(User::factory()->create(), $site->id));
            self::fail('Expected PublishBlocked.');
        } catch (PublishBlocked $blocked) {
            self::assertSame(['problems.publish.notConfigured'], Problems::keys($blocked->problems));
            self::assertSame('CMS_SITE_EXAMPLE_JENKINS_JOB_URL', $blocked->problems[0]->values['variables']);
        }

        self::assertSame(0, Publish::query()->count());
    }

    public function test_publish_is_blocked_by_export_problems(): void
    {
        $site = Sites::main();
        Sites::tokens();
        Sites::env(Sites::KEY, ['JENKINS_JOB_URL' => self::JOB]);
        Http::fake();

        try {
            CommandBus::dispatch(new StartPublishCommand(User::factory()->create(), $site->id));
            self::fail('Expected PublishBlocked.');
        } catch (PublishBlocked $blocked) {
            self::assertContains('problems.export.noDefaultPage', Problems::keys($blocked->problems));
        }

        Http::assertNothingSent();
        self::assertSame(0, Publish::query()->count());
    }

    public function test_a_jenkins_failure_marks_the_publish_failed(): void
    {
        $site = $this->configuredSite();
        Http::fake([self::JOB . '/buildWithParameters' => Http::response('nope', 500)]);

        $publish = CommandBus::dispatch(new StartPublishCommand(User::factory()->create(), $site->id));

        self::assertSame(PublishStatus::Failed, $publish->status);
        self::assertStringContainsString('HTTP 500', (string) $publish->message);
    }

    public function test_a_publish_without_a_result_times_out(): void
    {
        $siteId = Sites::main()->id;
        $stale = Publish::query()->create(['site_id' => $siteId, 'status' => PublishStatus::Running, 'started_at' => now()->subMinutes(31)]);

        self::assertNull(QueryBus::execute(new GetPublishOverviewQuery($siteId))->currentId);
        self::assertSame(PublishStatus::Failed, $stale->refresh()->status);
        self::assertSame('admin.labels.publish.timedOut', $stale->message_key);
    }

    public function test_refresh_polls_the_queue_and_then_the_build(): void
    {
        $queue = 'https://jenkins.example.com/queue/item/42';
        $build = 'https://jenkins.example.com/job/site/7/';
        $publish = $this->queuedPublish($queue);
        Http::fake([
            $queue . '/api/json' => Http::sequence()->push(['executable' => null])->push(['executable' => ['url' => $build]]),
            rtrim($build, '/') . '/api/json' => Http::sequence()->push(['building' => true, 'result' => null])->push(['building' => false, 'result' => 'SUCCESS']),
        ]);

        self::assertSame(PublishStatus::Queued, CommandBus::dispatch(new RefreshPublishCommand($publish->id))->status);

        self::assertSame(PublishStatus::Running, CommandBus::dispatch(new RefreshPublishCommand($publish->id))->status);
        self::assertSame($build, $publish->refresh()->build_url);

        self::assertSame(PublishStatus::Success, CommandBus::dispatch(new RefreshPublishCommand($publish->id))->status);
        self::assertNotNull($publish->refresh()->finished_at);
    }

    public function test_refresh_rejects_an_unexpected_jenkins_answer(): void
    {
        $queue = 'https://jenkins.example.com/queue/item/42';
        $publish = $this->queuedPublish($queue);
        Http::fake([$queue . '/api/json' => Http::response('<html>login</html>')]);

        $this->expectExceptionMessage('Unexpected Jenkins response');

        CommandBus::dispatch(new RefreshPublishCommand($publish->id));
    }

    public function test_unpublished_changes_are_detected(): void
    {
        $site = SampleContent::create();
        self::assertTrue(QueryBus::execute(new GetPublishOverviewQuery($site->id))->hasUnpublishedChanges);

        $this->travelTo(now()->addMinute());
        Publish::query()->create(['site_id' => $site->id, 'status' => PublishStatus::Success, 'started_at' => now(), 'finished_at' => now()]);

        self::assertFalse(QueryBus::execute(new GetPublishOverviewQuery($site->id))->hasUnpublishedChanges);
    }

    public function test_a_stuck_publish_can_be_marked_failed_by_an_admin(): void
    {
        $publish = Publish::query()->create(['site_id' => Sites::main()->id, 'status' => PublishStatus::Running, 'started_at' => now()]);
        $admin = User::factory()->create(['name' => 'Ada']);

        $outcome = CommandBus::dispatch(new MarkPublishFailedCommand($publish->id, $admin));

        self::assertSame(PublishStatus::Failed, $outcome->status);
        $note = Publish::query()->findOrFail($publish->id)->note();
        self::assertSame('admin.labels.publish.markedFailed', $note?->key);
        self::assertSame(['user' => 'Ada'], $note->values);
    }

    public function test_a_late_result_of_a_finished_publish_is_recorded_with_a_note(): void
    {
        $publish = Publish::query()->create(['site_id' => Sites::main()->id, 'status' => PublishStatus::Failed, 'started_at' => now(), 'finished_at' => now()]);

        $outcome = CommandBus::dispatch(new FinishPublishCommand($publish->id, success: true, buildUrl: null, contentHash: 'sha256:abc', message: 'Deployed.'));

        self::assertSame(PublishStatus::Success, $outcome->status);
        $note = Publish::query()->findOrFail($publish->id)->note();
        self::assertSame('admin.labels.publish.lateWith', $note?->key);
        self::assertSame(['message' => 'Deployed.'], $note->values);
        self::assertSame('sha256:abc', $publish->refresh()->content_hash);
    }

    public function test_a_repeated_late_result_is_recorded_and_announced_once(): void
    {
        $publish = Publish::query()->create(['site_id' => Sites::main()->id, 'status' => PublishStatus::Failed, 'started_at' => now(), 'finished_at' => now()]);
        Event::fake([PublishFinished::class]);

        // The publisher sends the result again when it got no answer, also for a build that finished unstable.
        foreach ([false, true] as $unstable) {
            CommandBus::dispatch(new FinishPublishCommand($publish->id, success: true, buildUrl: null, contentHash: 'sha256:abc', message: 'Deployed.', unstable: $unstable));
            $finishedAt = $publish->refresh()->finished_at;
            $this->travel(1)->minute();
            CommandBus::dispatch(new FinishPublishCommand($publish->id, success: true, buildUrl: null, contentHash: 'sha256:abc', message: 'Deployed.', unstable: $unstable));

            self::assertEquals($finishedAt, $publish->refresh()->finished_at);
        }

        Event::assertDispatchedTimes(PublishFinished::class, 2);
    }

    /** The site of the sample content with the secrets and the Jenkins job a publish needs. */
    private function configuredSite(): Site
    {
        $site = SampleContent::create();
        Sites::tokens(SampleContent::SITE_KEY);
        Sites::env(SampleContent::SITE_KEY, ['JENKINS_JOB_URL' => self::JOB]);

        return $site;
    }

    private function queuedPublish(string $queueUrl): Publish
    {
        Sites::env(Sites::KEY, ['JENKINS_JOB_URL' => self::JOB]);

        return Publish::query()->create(['site_id' => Sites::main()->id, 'status' => PublishStatus::Queued, 'started_at' => now(), 'build_ref' => $queueUrl]);
    }
}
