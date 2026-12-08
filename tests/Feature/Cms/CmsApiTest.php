<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\Cms\PublishStatus;
use App\Infrastructure\Models\Publish;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PageFixtures;
use Tests\Support\SampleContent;
use Tests\Support\Sites;
use Tests\TestCase;

final class CmsApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(PublicMediaStore::MEDIA_DISK);
        Storage::fake(PublicMediaStore::DISK);
    }

    public function test_the_export_is_disabled_without_a_token(): void
    {
        Sites::main();

        $this->getJson('/cms-api/v1/export')->assertNotFound();
        $this->withToken('export-secret')->getJson('/cms-api/v1/export')->assertNotFound();
    }

    public function test_the_export_requires_the_bearer_token(): void
    {
        Sites::main();
        Sites::tokens();

        $this->getJson('/cms-api/v1/export')->assertUnauthorized();
        $this->withToken('wrong')->getJson('/cms-api/v1/export')->assertUnauthorized();
        $this->withToken(Sites::CALLBACK_TOKEN)->getJson('/cms-api/v1/export')->assertUnauthorized();
    }

    public function test_the_export_returns_the_contract_and_publishes_the_media(): void
    {
        SampleContent::create();
        Sites::tokens(SampleContent::SITE_KEY);

        $response = $this->withToken(Sites::EXPORT_TOKEN)->getJson('/cms-api/v1/export')->assertOk();

        $response
            ->assertJsonPath('schemaVersion', 2)
            ->assertJsonPath('site.key', SampleContent::SITE_KEY)
            ->assertJsonPath('locales.0.code', 'en')
            ->assertJsonPath('pages.0.slug', 'home');

        $url = $response->json('locales.0.settings.ogImage.url');
        self::assertIsString($url);
        self::assertStringStartsWith('/_cms/', $url);
        Storage::disk(PublicMediaStore::DISK)->assertExists(substr($url, strlen('/_cms/')));
    }

    public function test_the_token_picks_the_site_whose_content_is_exported(): void
    {
        $first = Sites::main();
        $second = Sites::create('other', ['en'], 'https://other.example.com');
        PageFixtures::page('home', 'Main home', home: true, site: $first);
        PageFixtures::page('start', 'Other start', home: true, site: $second);
        Sites::tokens('main', 'main-export', 'main-callback');
        Sites::tokens('other', 'other-export', 'other-callback');
        $first->settingsFor('en')->update(['site_name' => 'Main']);
        $second->settingsFor('en')->update(['site_name' => 'Other']);

        $this->withToken('main-export')->getJson('/cms-api/v1/export')
            ->assertOk()
            ->assertJsonPath('site.key', 'main')
            ->assertJsonPath('pages.0.slug', 'home');
        $this->withToken('other-export')->getJson('/cms-api/v1/export')
            ->assertOk()
            ->assertJsonPath('site.key', 'other')
            ->assertJsonPath('pages.0.slug', 'start');
    }

    public function test_a_numeric_site_key_and_a_token_shared_by_two_sites(): void
    {
        $numeric = Sites::create('123', ['en'], 'https://numeric.example.com');
        $main = Sites::main();
        PageFixtures::page('home', 'Numeric home', home: true, site: $numeric);
        PageFixtures::page('home', 'Main home', home: true, site: $main);
        Sites::tokens('123', 'numeric-export');
        Sites::tokens('main', 'main-export');

        $this->withToken('main-export')->getJson('/cms-api/v1/export')->assertOk()->assertJsonPath('site.key', 'main');
        $this->withToken('numeric-export')->getJson('/cms-api/v1/export')->assertOk()->assertJsonPath('site.key', '123');

        // A token two sites share cannot say which site asks: it is refused for both.
        Sites::tokens('123', 'shared-export');
        Sites::tokens('main', 'shared-export');
        $this->withToken('shared-export')->getJson('/cms-api/v1/export')->assertUnauthorized();
    }

    public function test_the_token_of_a_site_never_picks_a_site_with_a_numerically_equal_key(): void
    {
        $plain = Sites::create('123', ['en'], 'https://plain.example.com');
        $padded = Sites::create('0123', ['en'], 'https://padded.example.com');
        PageFixtures::page('home', 'Plain home', home: true, site: $plain);
        PageFixtures::page('home', 'Padded home', home: true, site: $padded);
        Sites::tokens('123', 'plain-export');
        Sites::tokens('0123', 'padded-export');

        $this->withToken('plain-export')->getJson('/cms-api/v1/export')->assertOk()->assertJsonPath('site.key', '123');
        $this->withToken('padded-export')->getJson('/cms-api/v1/export')->assertOk()->assertJsonPath('site.key', '0123');
    }

    public function test_the_export_refuses_content_that_breaks_the_contract(): void
    {
        Sites::main();
        Sites::tokens();

        $this->withToken(Sites::EXPORT_TOKEN)->getJson('/cms-api/v1/export')
            ->assertStatus(422)
            ->assertJsonPath('problems.0', 'There is no published page in the default language.');
    }

    public function test_the_allowlist_rejects_other_addresses(): void
    {
        config(['cms.api_allowed_ips' => ['198.51.100.0/24']]);
        SampleContent::create();
        Sites::tokens(SampleContent::SITE_KEY);

        $this->withToken(Sites::EXPORT_TOKEN)->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->getJson('/cms-api/v1/export')->assertForbidden();
        $this->withToken(Sites::EXPORT_TOKEN)->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->getJson('/cms-api/v1/export')->assertOk();
    }

    public function test_the_callback_records_the_result(): void
    {
        $site = Sites::main();
        Sites::tokens();
        $publish = Publish::query()->create(['site_id' => $site->id, 'status' => PublishStatus::Running, 'started_at' => now()]);

        $this->postJson("/cms-api/v1/publishes/{$publish->id}/status", ['result' => 'SUCCESS'])->assertUnauthorized();
        $this->withToken(Sites::EXPORT_TOKEN)->postJson("/cms-api/v1/publishes/{$publish->id}/status", ['result' => 'SUCCESS'])->assertUnauthorized();

        $this->withToken(Sites::CALLBACK_TOKEN)
            ->postJson("/cms-api/v1/publishes/{$publish->id}/status", [
                'result' => 'UNSTABLE',
                'buildUrl' => 'https://jenkins.example.com/job/site/12/',
                'contentHash' => 'sha256:abc',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $publish->refresh();
        self::assertSame(PublishStatus::Success, $publish->status);
        self::assertSame('sha256:abc', $publish->content_hash);
        self::assertSame('admin.labels.publish.unstable', $publish->message_key);
    }

    public function test_the_callback_of_a_site_cannot_report_the_publish_of_another_site(): void
    {
        $main = Sites::main();
        Sites::create('other');
        Sites::tokens('main', 'main-export', 'main-callback');
        Sites::tokens('other', 'other-export', 'other-callback');
        $publish = Publish::query()->create(['site_id' => $main->id, 'status' => PublishStatus::Running, 'started_at' => now()]);

        $this->withToken('other-callback')->postJson("/cms-api/v1/publishes/{$publish->id}/status", ['result' => 'SUCCESS'])->assertNotFound();

        self::assertSame(PublishStatus::Running, $publish->refresh()->status);
    }

    public function test_a_failed_build_is_recorded_as_failed(): void
    {
        $site = Sites::main();
        Sites::tokens();
        $publish = Publish::query()->create(['site_id' => $site->id, 'status' => PublishStatus::Running, 'started_at' => now()]);

        $this->withToken(Sites::CALLBACK_TOKEN)->postJson("/cms-api/v1/publishes/{$publish->id}/status", ['result' => 'FAILURE'])->assertOk();

        self::assertSame(PublishStatus::Failed, $publish->refresh()->status);
    }

    public function test_the_callback_rejects_a_body_without_a_result(): void
    {
        $site = Sites::main();
        Sites::tokens();
        $publish = Publish::query()->create(['site_id' => $site->id, 'status' => PublishStatus::Running, 'started_at' => now()]);

        $this->withToken(Sites::CALLBACK_TOKEN)
            ->postJson("/cms-api/v1/publishes/{$publish->id}/status", ['buildUrl' => 'not a url'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['result', 'buildUrl']);

        self::assertSame(PublishStatus::Running, $publish->refresh()->status);
    }
}
