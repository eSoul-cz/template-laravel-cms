<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Cms;

use App\Application\Cms\CmsSettings;
use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\PublishTrigger;
use App\Infrastructure\Models\Publish;
use App\Infrastructure\Models\Site;

/** Which publish of a site is in progress and which one last reached it; shared by the publish queries and commands. */
final readonly class CurrentPublish
{
    /**
     * The latest publish of the site in progress (with the publisher several may be). The callback of the build is best
     * effort, so a publish without a result for longer than CMS_PUBLISH_TIMEOUT is marked failed when read; otherwise it
     * would stay in progress, and with Jenkins block the next publish, forever.
     */
    public function get(int $siteId): ?Publish
    {
        Publish::query()
            ->where('site_id', $siteId)
            ->whereIn('status', [PublishStatus::Queued, PublishStatus::Running])
            ->where('started_at', '<', now()->subMinutes(CmsSettings::publishTimeoutMinutes()))
            ->update([
                'status' => PublishStatus::Failed,
                'message' => null,
                'message_key' => 'admin.labels.publish.timedOut',
                'message_values' => null,
                'finished_at' => now(),
            ]);

        return Publish::query()
            ->where('site_id', $siteId)
            ->whereIn('status', [PublishStatus::Queued, PublishStatus::Running])
            ->latest('id')
            ->first();
    }

    /**
     * The newest successful build: the one with the newest release. The publisher names releases `rYYYYMMDDTHHMMSSZ-<sha>`,
     * so they sort by deploy time, while the callbacks of different builds (and their retries) can arrive in any order; a publish
     * without a release (a build service that names none) goes by when its result arrived, then by id. A rollback is no build.
     * What the site serves is {@see self::live()}.
     */
    public function lastSuccessful(int $siteId): ?Publish
    {
        $successful = Publish::query()->where('site_id', $siteId)->where('status', PublishStatus::Success)->where('trigger', '!=', PublishTrigger::Rollback);

        return (clone $successful)->whereNotNull('release')->orderByDesc('release')->orderByDesc('finished_at')->orderByDesc('id')->first()
            ?? $successful->orderByDesc('finished_at')->orderByDesc('id')->first();
    }

    /**
     * The rollback the site still serves, or may serve: the last successful one, or one whose answer was lost and whose
     * outcome is not known (PublishStatus::Unknown). A build replaces it once it installed a release newer than the one the
     * rollback left (a publish, Rebuild now, a publisher's start build after a deploy). The release decides, not the order
     * of the rows: a late or repeated report of a build from before the rollback (a start report sent again) names an older
     * release and replaces nothing, and a publish started while the rollback was recorded replaces it once it is installed.
     * Without a known release left behind, the order of the rows decides.
     */
    public function rollback(int $siteId): ?Publish
    {
        $rollback = Publish::query()->where('site_id', $siteId)->where('trigger', PublishTrigger::Rollback)
            ->whereIn('status', [PublishStatus::Success, PublishStatus::Unknown])->latest('id')->first();

        if ($rollback === null) {
            return null;
        }

        $builds = Publish::query()->where('site_id', $siteId)->where('trigger', '!=', PublishTrigger::Rollback)->where('status', PublishStatus::Success);
        $left = max((string) $rollback->previous_release, (string) $rollback->release);
        $replaced = $rollback->previous_release !== null
            ? $builds->where('release', '>', $left)->exists()
            : $builds->where('id', '>', $rollback->id)->exists();

        return $replaced ? null : $rollback;
    }

    /**
     * The build the site serves: after a rollback the build that made the release it switched to (the rollback itself when
     * the history does not hold that build), else the newest successful build. A rollback whose outcome is not known changes
     * nothing here.
     */
    public function live(int $siteId): ?Publish
    {
        $rollback = $this->rollback($siteId);

        if ($rollback === null || $rollback->status !== PublishStatus::Success) {
            return $this->lastSuccessful($siteId);
        }

        return Publish::query()->where('site_id', $siteId)->where('release', $rollback->release)->where('trigger', '!=', PublishTrigger::Rollback)
            ->where('status', PublishStatus::Success)->latest('id')->first() ?? $rollback;
    }

    /** Whether a rollback the site still serves holds its automatic publishing until an administrator resumes it. */
    public function autoPublishPaused(int $siteId): bool
    {
        return Site::query()->whereKey($siteId)->where('auto_publish_paused', true)->exists() && $this->rollback($siteId) !== null;
    }

    /** The content hash the site has or is about to have: that of the newest publish in progress, else of the live build. */
    public function newestHash(int $siteId): ?string
    {
        return ($this->get($siteId) ?? $this->live($siteId))?->content_hash;
    }
}
