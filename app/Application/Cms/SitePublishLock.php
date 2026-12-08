<?php

declare(strict_types=1);

namespace App\Application\Cms;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/**
 * The lock of a site's publishing. Automatic publishing holds it from its check of the pause to the start of the publish
 * (`AutoPublishSite`), and a rollback holds it from the call to the publisher until it has paused automatic publishing
 * (`RollBackSiteCommandHandler`): an automatic publish never starts between a rollback and its pause.
 */
final class SitePublishLock
{
    public static function of(int $siteId, int $seconds): Lock
    {
        return Cache::lock("cms.auto_publish.run.{$siteId}", $seconds);
    }
}
