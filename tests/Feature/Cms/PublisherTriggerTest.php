<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Application\Cms\CmsSettings;
use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\Cms\PublishBlocked;
use App\Domain\Cms\PublishStatus;
use App\Domain\CQRS\Command\Cms\RefreshPublishCommand;
use App\Domain\CQRS\Command\Cms\StartPublishCommand;
use App\Infrastructure\Models\Publish;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use LogicException;
use RuntimeException;
use Tests\Support\Problems;
use Tests\Support\SampleContent;
use Tests\Support\Sites;
use Tests\TestCase;

/** Publishing with CMS_BUILD_TRIGGER=publisher, the default (ADR-0010 Decision 4), against the API agreed with the publisher. */
final class PublisherTriggerTest extends TestCase
{
    private const string PUBLISHER = 'http://publisher-example:8787';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(PublicMediaStore::MEDIA_DISK);
    }

    public function test_publish_asks_the_publisher_of_the_site(): void
    {
        $site = $this->configuredSite();
        Http::fake([self::PUBLISHER . '/publishes' => Http::response(['publishId' => 1, 'state' => 'queued'], 202)]);

        $publish = CommandBus::dispatch(new StartPublishCommand(User::factory()->create(), $site->id));

        self::assertSame(PublishStatus::Queued, $publish->status);
        self::assertSame(self::PUBLISHER . "/publishes/{$publish->id}", $publish->buildRef);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::PUBLISHER . '/publishes'
            && $request->method() === 'POST'
            && $request->data() === ['publishId' => $publish->id, 'trigger' => 'manual']
            && $request->hasHeader('Authorization', 'Bearer publisher-secret'));
    }

    public function test_a_publish_starts_while_another_one_runs(): void
    {
        $site = $this->configuredSite();
        Publish::query()->create(['site_id' => $site->id, 'status' => PublishStatus::Running, 'started_at' => now()]);
        Http::fake([self::PUBLISHER . '/publishes' => Http::response(['state' => 'queued'], 202)]);

        $publish = CommandBus::dispatch(new StartPublishCommand(User::factory()->create(), $site->id));

        self::assertSame(PublishStatus::Queued, $publish->status);
        self::assertSame(2, Publish::query()->whereIn('status', [PublishStatus::Queued, PublishStatus::Running])->count());
    }

    public function test_an_answer_other_than_202_or_no_answer_fails_the_publish(): void
    {
        $site = $this->configuredSite();
        Http::fake([self::PUBLISHER . '/publishes' => Http::sequence()
            ->push(['error' => 'state cannot be written'], 503)
            ->push(['publishId' => 1, 'state' => 'queued'], 200)
            ->pushFailedConnection()]);
        $user = User::factory()->create();

        $messages = [];

        foreach ([1, 2, 3] as $attempt) {
            $outcome = CommandBus::dispatch(new StartPublishCommand($user, $site->id));
            self::assertSame(PublishStatus::Failed, $outcome->status, "attempt {$attempt}");
            $messages[] = $outcome->message;
        }

        self::assertSame([
            'The publisher responded with HTTP 503.',
            'The publisher responded with HTTP 200.',
            'The publisher cannot be reached at ' . self::PUBLISHER . '.',
        ], $messages);
    }

    public function test_publish_is_blocked_without_the_publisher_token(): void
    {
        $site = $this->configuredSite();
        Sites::env(SampleContent::SITE_KEY, ['PUBLISHER_TOKEN' => null]);
        Http::fake();

        try {
            CommandBus::dispatch(new StartPublishCommand(User::factory()->create(), $site->id));
            self::fail('Expected PublishBlocked.');
        } catch (PublishBlocked $blocked) {
            self::assertSame(['problems.publish.notConfigured'], Problems::keys($blocked->problems));
            self::assertSame('CMS_SITE_EXAMPLE_PUBLISHER_TOKEN', $blocked->problems[0]->values['variables']);
        }

        Http::assertNothingSent();
    }

    public function test_the_publisher_address_comes_from_the_template(): void
    {
        $site = $this->configuredSite();
        config(['cms.publisher.url' => 'http://{site}-publisher.internal:9000/']);
        Http::fake(['*' => Http::response(['state' => 'queued'], 202)]);

        CommandBus::dispatch(new StartPublishCommand(User::factory()->create(), $site->id));

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://example-publisher.internal:9000/publishes');
    }

    public function test_refresh_reads_the_state_and_release_from_the_publisher(): void
    {
        $publish = $this->queuedPublish();
        Http::fake([$publish->build_ref => Http::sequence()
            ->push(['publishId' => $publish->id, 'state' => 'running', 'release' => null, 'message' => null])
            ->push(['publishId' => $publish->id, 'state' => 'success', 'release' => 'r20261207T120000Z-abc1234', 'message' => 'Installed.'])]);

        self::assertSame(PublishStatus::Running, CommandBus::dispatch(new RefreshPublishCommand($publish->id))->status);
        self::assertSame(PublishStatus::Success, CommandBus::dispatch(new RefreshPublishCommand($publish->id))->status);

        $publish->refresh();
        self::assertSame(['r20261207T120000Z-abc1234', 'Installed.'], [$publish->release, $publish->message]);
        self::assertNotNull($publish->finished_at);
    }

    public function test_a_publish_the_publisher_does_not_know_fails(): void
    {
        $publish = $this->queuedPublish();
        Http::fake([$publish->build_ref => Http::response(['error' => 'unknown'], 404)]);

        $outcome = CommandBus::dispatch(new RefreshPublishCommand($publish->id));

        self::assertSame(PublishStatus::Failed, $outcome->status);
        self::assertSame('The publisher does not know this publish.', $outcome->message);
    }

    public function test_refresh_rejects_an_unexpected_answer_and_a_foreign_address(): void
    {
        $publish = $this->queuedPublish();
        Http::fake([$publish->build_ref => Http::response(['state' => 'done'])]);

        try {
            CommandBus::dispatch(new RefreshPublishCommand($publish->id));
            self::fail('An unknown state was accepted.');
        } catch (RuntimeException $exception) {
            self::assertSame('Unexpected publisher response (state/release/message).', $exception->getMessage());
        }

        $publish->update(['build_ref' => 'https://evil.example.net/publishes/1']);

        $this->expectExceptionMessage('Unexpected publisher response (a publish of another address).');

        CommandBus::dispatch(new RefreshPublishCommand($publish->id));
    }

    public function test_the_callback_records_the_release(): void
    {
        $publish = $this->queuedPublish();

        $this->withToken(Sites::CALLBACK_TOKEN)
            ->postJson("/cms-api/v1/publishes/{$publish->id}/status", ['result' => 'SUCCESS', 'contentHash' => 'sha256:abc', 'release' => 'r20261207T120000Z-abc1234', 'message' => 'Installed.'])
            ->assertOk();

        $publish->refresh();
        self::assertSame(PublishStatus::Success, $publish->status);
        self::assertSame(['r20261207T120000Z-abc1234', 'sha256:abc'], [$publish->release, $publish->content_hash]);
    }

    public function test_an_unknown_build_trigger_is_a_configuration_error(): void
    {
        config(['cms.build_trigger' => 'github']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('CMS_BUILD_TRIGGER must be "publisher" or "jenkins".');

        CmsSettings::buildTrigger();
    }

    /** The site of the sample content with the secrets a publish needs. */
    private function configuredSite(): Site
    {
        $site = SampleContent::create();
        Sites::tokens(SampleContent::SITE_KEY);
        Sites::env(SampleContent::SITE_KEY, ['PUBLISHER_TOKEN' => 'publisher-secret']);

        return $site;
    }

    private function queuedPublish(): Publish
    {
        $site = Sites::main();
        Sites::tokens();
        Sites::env(Sites::KEY, ['PUBLISHER_TOKEN' => 'publisher-secret']);
        $publish = Publish::query()->create(['site_id' => $site->id, 'status' => PublishStatus::Queued, 'started_at' => now()]);
        $publish->update(['build_ref' => "http://publisher-main:8787/publishes/{$publish->id}"]);

        return $publish;
    }
}
