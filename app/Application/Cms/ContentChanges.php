<?php

declare(strict_types=1);

namespace App\Application\Cms;

use App\Domain\Cms\DeployScheme;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Time of the last content change of each site, kept in the cache. Content reaches a site only through a publish, so
 * the admin shows pending changes. The model events of pages, settings and sites call `touch()` with the sites a change
 * may affect (a page's sites before and after the change, the site of a settings change). Whether a site really changed is
 * decided by the hash of its export against its last successful publish (`GetPublishOverviewQuery`). An empty cache (new
 * deploy, cleared cache) is estimated from the latest `updated_at` by the publish overview query.
 *
 * With `DEPLOY_SCHEME=auto` it also announces {@see SitesChanged}: this is the one place every accepted change passes, the
 * admin's and the AI connector's alike, so automatic publishing hooks in here (ADR-0010 Decision 9). The event is sent after
 * the surrounding transaction commits (a rolled back change announces nothing), so what hears it, a queued job with a unique
 * lock included, sees the committed change and never holds a lock for a change that did not happen.
 */
final class ContentChanges
{
    private const string CACHE_KEY = 'cms.content_changed_at.';

    /** How many changes were announced in this process; a form compares it before and after a save to know whether the save publishes. */
    private static int $announced = 0;

    public static function touch(int ...$siteIds): void
    {
        $now = now()->toIso8601String();
        $siteIds = array_values(array_unique($siteIds));

        foreach ($siteIds as $siteId) {
            Cache::forever(self::CACHE_KEY . $siteId, $now);
        }

        if ($siteIds !== [] && CmsSettings::deployScheme() === DeployScheme::Auto) {
            $user = auth()->id();
            self::$announced++;
            DB::afterCommit(static fn () => event(new SitesChanged($siteIds, is_int($user) ? $user : null)));
        }
    }

    /** @see self::$announced */
    public static function announced(): int
    {
        return self::$announced;
    }

    public static function cachedAt(int $siteId): ?CarbonImmutable
    {
        $cached = Cache::get(self::CACHE_KEY . $siteId);

        return is_string($cached) ? CarbonImmutable::parse($cached) : null;
    }
}
