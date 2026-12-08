<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Cms;

use App\Application\Cms\CmsSettings;
use App\Domain\Cms\PublishStatus;
use App\Infrastructure\Models\Publish;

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
                'message' => 'Timed out: the build reported no result in time.',
                'finished_at' => now(),
            ]);

        return Publish::query()
            ->where('site_id', $siteId)
            ->whereIn('status', [PublishStatus::Queued, PublishStatus::Running])
            ->latest('id')
            ->first();
    }

    /**
     * The publish that is live: the successful one with the newest release. The publisher names releases `rYYYYMMDDTHHMMSSZ-<sha>`,
     * so they sort by deploy time, while the callbacks of different builds (and their retries) can arrive in any order; a publish
     * without a release (a build service that names none) goes by when its result arrived, then by id.
     */
    public function lastSuccessful(int $siteId): ?Publish
    {
        $successful = Publish::query()->where('site_id', $siteId)->where('status', PublishStatus::Success);

        return (clone $successful)->whereNotNull('release')->orderByDesc('release')->orderByDesc('finished_at')->orderByDesc('id')->first()
            ?? $successful->orderByDesc('finished_at')->orderByDesc('id')->first();
    }

    /** The content hash the site has or is about to have: that of the newest publish in progress, else of the last successful one. */
    public function newestHash(int $siteId): ?string
    {
        return ($this->get($siteId) ?? $this->lastSuccessful($siteId))?->content_hash;
    }
}
