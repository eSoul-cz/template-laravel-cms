<?php

declare(strict_types=1);

namespace App\Infrastructure\Cms;

use App\Application\Cms\CmsSettings;
use App\Application\Cms\SitePublishLock;
use App\Domain\Cms\PublishBlocked;
use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\PublishTrigger;
use App\Domain\CQRS\Cms\CurrentPublish;
use App\Domain\CQRS\Command\Cms\StartPublishCommand;
use App\Domain\CQRS\Query\Cms\ExportContentQuery;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use DateTimeInterface;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;

/**
 * Publishes a site after a burst of content changes, with `DEPLOY_SCHEME=auto` (ADR-0010 Decision 9). Every change queues a
 * job, delayed by the debounce; the job waits while the burst goes on (the last change younger than
 * CMS_AUTO_PUBLISH_DEBOUNCE, the first younger than CMS_AUTO_PUBLISH_MAX_WAIT), then:
 *
 * - content with export problems is not published: the editor is told why, the site stays on its last release;
 * - content the site already has, or is about to have (the hash of the newest publish in progress, else of the last
 *   successful one), is not published again;
 * - otherwise it starts a publish with the trigger `auto` and the last editor as its user. When the publisher cannot be
 *   reached it tries again after 10 s, 60 s and 5 min, then the editor and the administrators are told.
 *
 * Without a burst the export decides, unless the burst ended and nothing changed since (another copy of the job ended it, a
 * marker says so): then there is nothing to do. When the cache lost the burst, content that differs from what the site has or is
 * about to have is published, for no editor in particular.
 *
 * Uniqueness holds only until a job starts processing, and a job that waits releases itself, so several copies of the job of
 * one site can exist, and several workers can run them at once. Therefore the burst, not the job, is the truth: every copy
 * reads it, and the step from the export to the end of the burst runs under a lock of the site (a copy that cannot get it
 * releases itself for a second and looks again). The copy that settles the burst ends it; the others find it gone, or a
 * newer burst they wait for. After a failed try the burst stores when the next one may be made, and every copy waits for it.
 * A change is never lost: the burst ends only if no change came after it was read.
 *
 * The `sync` queue connection neither delays nor re-queues: a job running on it publishes at once, and a publisher that
 * cannot be reached is reported at once. Waiting for a burst to settle needs a real queue.
 */
final class AutoPublishSite implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** The waits before the next tries to start a publish the publisher did not accept. */
    public const array BACKOFF = [10, 60, 300];

    /** Longer than the export and the call to the publisher; a crashed worker frees the site after it. */
    private const int LOCK_SECONDS = 120;

    /** Room for the waits for the lock of the site and for a busy queue, on top of the longest wait and the backoff. */
    private const int RETRY_SLACK_SECONDS = 600;

    public function __construct(public readonly int $siteId) {}

    /**
     * How long a queued copy of the job may keep trying, from its dispatch: the longest wait of a burst (the first delay is
     * at most that, and the burst settles by it) plus the waits between the tries to start a publish. The window follows
     * `CMS_AUTO_PUBLISH_MAX_WAIT`, so a long debounce or longest wait never lets the job expire before its first run.
     */
    public static function retryWindowSeconds(): int
    {
        return CmsSettings::autoPublishMaxWaitSeconds() + array_sum(self::BACKOFF) + self::RETRY_SLACK_SECONDS;
    }

    public function uniqueId(): string
    {
        return (string) $this->siteId;
    }

    /** Waiting for a burst to settle releases the job many times: the attempts are bounded by time, not by count. */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addSeconds(self::retryWindowSeconds());
    }

    public function handle(CurrentPublish $publishes, PublishNotifications $notifications): void
    {
        // One process runs a sync job: nothing to lock, and releasing it queues nothing. (A development set-up: a rollback in
        // another request is not kept out here.)
        if ($this->job instanceof SyncJob) {
            $this->publishBurst($publishes, $notifications, true);

            return;
        }

        // The same lock as a rollback's: the check of the pause and the start of the publish never straddle a rollback.
        $lock = SitePublishLock::of($this->siteId, self::LOCK_SECONDS);

        if ( ! $lock->get()) {
            $this->release(1);

            return;
        }

        try {
            $this->publishBurst($publishes, $notifications, false);
        } finally {
            $lock->release();
        }
    }

    private function publishBurst(CurrentPublish $publishes, PublishNotifications $notifications, bool $sync): void
    {
        // The cache may have lost the burst (a restart, an eviction): then the export decides, as if the burst had settled.
        $burst = AutoPublishBurst::of($this->siteId);

        // The burst this copy was queued for has ended and nothing changed since: only a burst the cache lost is the export's.
        if ($burst === null && AutoPublishBurst::finished($this->siteId)) {
            return;
        }

        if ($burst !== null && ! $sync) {
            // The wait after a failed try holds for every copy of the job, not only the one that failed.
            $wait = $burst->secondsToNextAttempt();

            if ($wait > 0) {
                $this->release($wait);

                return;
            }

            if ($burst->failures === 0 && $burst->settling()) {
                $this->release($burst->secondsToSettle());

                return;
            }
        }

        $site = Site::query()->find($this->siteId);
        $user = $burst?->userId === null ? null : User::query()->find($burst->userId);

        // A rollback holds automatic publishing until an administrator resumes it: the change waits, Resume publishes it.
        if ( ! $site instanceof Site || $publishes->autoPublishPaused($site->id)) {
            AutoPublishBurst::settle($this->siteId, $burst);

            return;
        }

        $export = QueryBus::execute(new ExportContentQuery($site->id));

        if ($export->problems !== []) {
            AutoPublishBurst::settle($site->id, $burst);
            $notifications->notPublished($site, $user, $export->problems);

            return;
        }

        if ($publishes->newestHash($site->id) === ($export->payload['contentHash'] ?? null)) {
            AutoPublishBurst::settle($site->id, $burst);

            return;
        }

        try {
            $outcome = CommandBus::dispatch(new StartPublishCommand($user, $site->id, PublishTrigger::Auto));
        } catch (PublishBlocked $blocked) {
            AutoPublishBurst::settle($site->id, $burst);
            $notifications->notPublished($site, $user, $blocked->problems);

            return;
        }

        if ($outcome->status !== PublishStatus::Failed) {
            AutoPublishBurst::settle($site->id, $burst);

            return;
        }

        $failed = AutoPublishBurst::failedOnce($site->id, $burst, $sync ? [] : self::BACKOFF);

        // A newer burst began meanwhile: the failure is not its own, it looks at its own debounce and tries.
        if ($failed === null) {
            $this->release(1);

            return;
        }

        if ($failed->nextAttempt !== null) {
            $this->release(self::BACKOFF[$failed->failures - 1]);

            return;
        }

        // The burst as read before the try: a change recorded during it (same burst, a newer last change) starts a new burst
        // instead of being ended unpublished. `$failed` only stands in for a burst the cache had lost.
        AutoPublishBurst::settle($site->id, $burst ?? $failed);
        $notifications->failedToStart($site, $user, $outcome->message);
    }
}
