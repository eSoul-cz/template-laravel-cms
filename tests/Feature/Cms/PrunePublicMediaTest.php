<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\PublishTrigger;
use App\Infrastructure\Models\Publish;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Sites;
use Tests\TestCase;

final class PrunePublicMediaTest extends TestCase
{
    public function test_it_deletes_only_files_unused_since_the_anchor_publish(): void
    {
        $disk = Storage::fake(PublicMediaStore::DISK);
        $disk->put('old.png', 'a');
        $disk->put('fresh.png', 'b');
        touch($disk->path('old.png'), now()->subDays(20)->getTimestamp());

        Publish::query()->create(['site_id' => Sites::main()->id, 'status' => PublishStatus::Success, 'started_at' => now()->subDays(10), 'finished_at' => now()->subDays(10)]);

        $this->artisan('cms:prune-public-media')->assertSuccessful();

        $disk->assertMissing('old.png');
        $disk->assertExists('fresh.png');
    }

    public function test_the_files_of_every_release_the_publisher_keeps_stay(): void
    {
        $disk = Storage::fake(PublicMediaStore::DISK);
        $site = Sites::main();
        // Built in this order: a rollback to the release of 50 days, then three newer builds, which the publisher keeps.
        $this->build($site->id, 'r20261009T000000Z-aaaaaaa', 60);
        $this->build($site->id, 'r20261019T000000Z-bbbbbbb', 50);
        Publish::factory()->release('r20261019T000000Z-bbbbbbb')->create(['site_id' => $site->id, 'trigger' => PublishTrigger::Rollback, 'started_at' => now()->subDays(40), 'finished_at' => now()->subDays(40)]);
        $this->build($site->id, 'r20261108T000000Z-ccccccc', 30);
        $this->build($site->id, 'r20261118T000000Z-ddddddd', 20);
        $this->build($site->id, 'r20261128T000000Z-eeeeeee', 10);

        // Each file was touched by the export of the one build that used it.
        foreach (['only-60.png' => 60, 'only-50.png' => 50, 'only-30.png' => 30] as $name => $days) {
            $disk->put($name, 'a');
            touch($disk->path($name), now()->subDays($days)->addMinute()->getTimestamp());
        }

        $this->artisan('cms:prune-public-media')->assertSuccessful();

        // The oldest kept release (30 days) can be rolled back to; the release of the replaced rollback is gone.
        $disk->assertExists('only-30.png');
        $disk->assertMissing('only-50.png');
        $disk->assertMissing('only-60.png');
    }

    public function test_nothing_is_pruned_while_the_site_serves_a_release_without_a_build(): void
    {
        $disk = Storage::fake(PublicMediaStore::DISK);
        $site = Sites::main();
        $this->build($site->id, 'r20261128T000000Z-eeeeeee', 10);
        // Rolled back to a release whose build the history does not hold: when its files were exported is not known.
        Publish::factory()->release('r20261009T000000Z-aaaaaaa')->create(['site_id' => $site->id, 'trigger' => PublishTrigger::Rollback, 'previous_release' => 'r20261128T000000Z-eeeeeee']);
        $disk->put('only-old.png', 'a');
        touch($disk->path('only-old.png'), now()->subDays(60)->getTimestamp());

        $this->artisan('cms:prune-public-media')->assertSuccessful();

        $disk->assertExists('only-old.png');
    }

    public function test_the_files_of_the_previous_release_older_than_the_newest_three_stay(): void
    {
        $disk = Storage::fake(PublicMediaStore::DISK);
        $site = Sites::main();
        // A rollback to the release of 50 days, then a build: the publisher keeps the rolled back release as the previous one.
        $this->build($site->id, 'r20261019T000000Z-bbbbbbb', 50);
        $this->build($site->id, 'r20261108T000000Z-ccccccc', 30);
        $this->build($site->id, 'r20261118T000000Z-ddddddd', 20);
        Publish::factory()->release('r20261019T000000Z-bbbbbbb')->create(['site_id' => $site->id, 'trigger' => PublishTrigger::Rollback, 'started_at' => now()->subDays(15), 'finished_at' => now()->subDays(15)]);
        $this->build($site->id, 'r20261128T000000Z-eeeeeee', 10);
        $disk->put('only-50.png', 'a');
        touch($disk->path('only-50.png'), now()->subDays(50)->addMinute()->getTimestamp());

        $this->artisan('cms:prune-public-media')->assertSuccessful();

        $disk->assertExists('only-50.png');
    }

    public function test_the_oldest_anchor_of_the_sites_limits_the_deletion(): void
    {
        $disk = Storage::fake(PublicMediaStore::DISK);
        $disk->put('older.png', 'a');
        $disk->put('between.png', 'b');
        $disk->put('fresh.png', 'c');
        touch($disk->path('older.png'), now()->subDays(20)->getTimestamp());
        touch($disk->path('between.png'), now()->subDays(12)->getTimestamp());

        // Site A was last published 10 days ago, site B only 15 days ago: B's build may still use what A has dropped.
        Publish::query()->create(['site_id' => Sites::main()->id, 'status' => PublishStatus::Success, 'started_at' => now()->subDays(10), 'finished_at' => now()->subDays(10)]);
        Publish::query()->create(['site_id' => Sites::create('other')->id, 'status' => PublishStatus::Success, 'started_at' => now()->subDays(15), 'finished_at' => now()->subDays(15)]);

        $this->artisan('cms:prune-public-media')->assertSuccessful();

        $disk->assertMissing('older.png');
        $disk->assertExists('between.png');
        $disk->assertExists('fresh.png');
    }

    public function test_a_failed_or_recent_publish_is_no_anchor(): void
    {
        $disk = Storage::fake(PublicMediaStore::DISK);
        $disk->put('old.png', 'a');
        touch($disk->path('old.png'), now()->subDays(20)->getTimestamp());
        $site = Sites::main();

        Publish::query()->create(['site_id' => $site->id, 'status' => PublishStatus::Failed, 'started_at' => now()->subDays(10), 'finished_at' => now()->subDays(10)]);
        Publish::query()->create(['site_id' => $site->id, 'status' => PublishStatus::Success, 'started_at' => now()->subDay(), 'finished_at' => now()->subDay()]);

        $this->artisan('cms:prune-public-media')->assertSuccessful();

        $disk->assertExists('old.png');
    }

    public function test_without_an_old_successful_publish_nothing_is_deleted(): void
    {
        $disk = Storage::fake(PublicMediaStore::DISK);
        $disk->put('old.png', 'a');
        touch($disk->path('old.png'), now()->subDays(20)->getTimestamp());

        $this->artisan('cms:prune-public-media')->assertSuccessful();

        $disk->assertExists('old.png');
    }

    public function test_a_site_without_a_recorded_publish_stops_the_pruning(): void
    {
        $disk = Storage::fake(PublicMediaStore::DISK);
        $disk->put('old.png', 'a');
        touch($disk->path('old.png'), now()->subDays(20)->getTimestamp());
        Publish::query()->create(['site_id' => Sites::main()->id, 'status' => PublishStatus::Success, 'started_at' => now()->subDays(10), 'finished_at' => now()->subDays(10)]);
        // Built and deployed long ago, but its result never arrived: it may still use old.png.
        Sites::create('other');

        $this->artisan('cms:prune-public-media')
            ->expectsOutputToContain('No successful publish older than 7 days of other, nothing to prune.')
            ->assertSuccessful();

        $disk->assertExists('old.png');
    }

    public function test_the_media_name_is_content_addressed_and_only_images_are_served(): void
    {
        $hash = hash('sha256', 'x');

        self::assertSame(substr($hash, 0, 20) . '.png', resolve(PublicMediaStore::class)->name($hash, 'image/png'));
        self::assertNull(resolve(PublicMediaStore::class)->name($hash, 'text/html'));
        self::assertNull(resolve(PublicMediaStore::class)->name('short', 'image/png'));
    }

    private function build(int $siteId, string $release, int $daysAgo): void
    {
        Publish::factory()->release($release)->create(['site_id' => $siteId, 'started_at' => now()->subDays($daysAgo), 'finished_at' => now()->subDays($daysAgo)]);
    }
}
