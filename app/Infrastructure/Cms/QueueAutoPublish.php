<?php

declare(strict_types=1);

namespace App\Infrastructure\Cms;

use App\Application\Cms\CmsSettings;
use App\Application\Cms\ContentChanges;
use App\Application\Cms\SitesChanged;
use App\Domain\CQRS\Cms\CurrentPublish;

/**
 * Records a change in its site's burst and queues the site's {@see AutoPublishSite}, delayed by the debounce but never by
 * more than the longest wait. It runs after the change was committed ({@see ContentChanges}). A site whose automatic
 * publishing a rollback paused gets neither: the change stays an unpublished change until an administrator resumes publishing.
 */
final readonly class QueueAutoPublish
{
    public function __construct(private CurrentPublish $publishes) {}

    public function handle(SitesChanged $event): void
    {
        foreach ($event->siteIds as $siteId) {
            if ($this->publishes->autoPublishPaused($siteId)) {
                continue;
            }

            AutoPublishBurst::record($siteId, $event->userId);

            AutoPublishSite::dispatch($siteId)->delay(now()->addSeconds(min(CmsSettings::autoPublishDebounceSeconds(), CmsSettings::autoPublishMaxWaitSeconds())));
        }
    }
}
