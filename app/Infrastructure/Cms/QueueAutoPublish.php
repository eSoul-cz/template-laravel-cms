<?php

declare(strict_types=1);

namespace App\Infrastructure\Cms;

use App\Application\Cms\CmsSettings;
use App\Application\Cms\ContentChanges;
use App\Application\Cms\SitesChanged;

/**
 * Records a change in its site's burst and queues the site's {@see AutoPublishSite}, delayed by the debounce but never by
 * more than the longest wait. It runs after the change was committed ({@see ContentChanges}).
 */
final readonly class QueueAutoPublish
{
    public function handle(SitesChanged $event): void
    {
        foreach ($event->siteIds as $siteId) {
            AutoPublishBurst::record($siteId, $event->userId);

            AutoPublishSite::dispatch($siteId)->delay(now()->addSeconds(min(CmsSettings::autoPublishDebounceSeconds(), CmsSettings::autoPublishMaxWaitSeconds())));
        }
    }
}
