<?php

declare(strict_types=1);

namespace App\Infrastructure\Cms;

use App\Application\Cms\CmsSettings;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The pending changes of a site with `DEPLOY_SCHEME=auto`, in the cache: the identity of the burst, the time of its first and
 * its last change, who made the last one, how often starting its publish failed and when the next try may be made. A change
 * after a quiet `CMS_AUTO_PUBLISH_DEBOUNCE` starts a new burst, with a new identity: what a job learned about an older burst
 * (a failure, an end) never applies to it.
 *
 * A burst that ended leaves a short-lived marker ({@see self::finished()}), so that a copy of the job queued for it can tell
 * a finished burst from a burst the cache lost.
 */
final class AutoPublishBurst
{
    private const string CACHE_KEY = 'cms.auto_publish.';

    /** How long the lock of a site's burst is held at most; the sections are a few cache calls long. */
    private const int LOCK_SECONDS = 10;

    public function __construct(
        public readonly string $id,
        public readonly CarbonImmutable $first,
        public readonly CarbonImmutable $last,
        public readonly ?int $userId,
        public readonly int $failures = 0,
        public readonly ?CarbonImmutable $nextAttempt = null,
    ) {}

    /**
     * Records a change. When the burst's lock cannot be had (it waits longer than the lock lives, so only a stuck cache gets
     * here) nothing is written: a write without the lock could overwrite a burst another process just ended or changed.
     * The change is not lost: the marker of a finished burst is dropped (its absence only makes a job compare the export), so
     * the job queued for the change finds the older burst or none, and publishes what the export shows.
     */
    public static function record(int $siteId, ?int $userId): void
    {
        try {
            self::locked($siteId, static function () use ($siteId, $userId): void {
                $now = CarbonImmutable::now();
                $burst = self::of($siteId);
                $continues = $burst !== null && $burst->last->greaterThan($now->subSeconds(CmsSettings::autoPublishDebounceSeconds()));

                Cache::forget(self::doneKey($siteId));
                self::put($siteId, $continues
                    ? new self($burst->id, $burst->first, $now, $userId ?? $burst->userId, $burst->failures, $burst->nextAttempt)
                    : self::start($now, $now, $userId ?? $burst?->userId));
            });
        } catch (LockTimeoutException $timeout) {
            Cache::forget(self::doneKey($siteId));
            Log::warning("The burst of changes of site {$siteId} was not recorded: its lock could not be had.", ['exception' => $timeout]);
        }
    }

    public static function of(int $siteId): ?self
    {
        $state = Cache::get(self::CACHE_KEY . $siteId);

        if ( ! is_array($state) || ! is_string($state['first'] ?? null) || ! is_string($state['last'] ?? null)) {
            return null;
        }

        return new self(
            is_string($state['id'] ?? null) ? $state['id'] : $state['first'],
            CarbonImmutable::parse($state['first']),
            CarbonImmutable::parse($state['last']),
            is_int($state['user'] ?? null) ? $state['user'] : null,
            is_int($state['failures'] ?? null) ? $state['failures'] : 0,
            is_string($state['next'] ?? null) ? CarbonImmutable::parse($state['next']) : null,
        );
    }

    /** The burst that ended last, and no change came since: a copy of its job finds nothing to do. */
    public static function finished(int $siteId): bool
    {
        return Cache::has(self::doneKey($siteId));
    }

    /**
     * Counts a failed start on `$burst` as it is now: a change recorded since it was read keeps its time and editor. The
     * failure belongs to that burst only: when the current burst is another one (a newer burst began meanwhile) nothing
     * is counted and null is returned; the newer burst has its own debounce and its full number of tries.
     * A burst the cache lost is started again from `$burst`, or from now when the job found none.
     *
     * `$backoff` are the waits before the next tries: the burst stores when the next try may be made, so that every copy of
     * the job waits for it; after the last wait (or with none) it stores no time and the caller gives up.
     *
     * @param  list<int>  $backoff
     */
    public static function failedOnce(int $siteId, ?self $burst, array $backoff): ?self
    {
        return self::locked($siteId, static function () use ($siteId, $burst, $backoff): ?self {
            $current = self::of($siteId);

            if ($current === null) {
                $base = $burst ?? self::start(CarbonImmutable::now(), CarbonImmutable::now(), null);
            } elseif ($burst !== null && $current->id === $burst->id) {
                $base = $current;
            } else {
                return null;
            }

            $failures = $base->failures + 1;
            $wait = $backoff[$failures - 1] ?? null;
            $failed = new self($base->id, $base->first, $base->last, $base->userId, $failures, $wait === null ? null : CarbonImmutable::now()->addSeconds($wait));
            self::put($siteId, $failed);

            return $failed;
        });
    }

    /**
     * Ends the burst, unless a change came after `$burst` was read: that change starts a new burst from now (the wait for
     * the settling and the longest wait count from this moment, not from the first change of the old one), which the next
     * job publishes. A newer burst than `$burst` is left as it is. The state is read again under the lock.
     */
    public static function settle(int $siteId, ?self $burst): void
    {
        if ($burst === null) {
            return;
        }

        self::locked($siteId, static function () use ($siteId, $burst): void {
            $current = self::of($siteId);

            if ($current === null || $current->id !== $burst->id) {
                return;
            }

            if ($current->last->equalTo($burst->last)) {
                Cache::forget(self::CACHE_KEY . $siteId);
                Cache::put(self::doneKey($siteId), $burst->id, now()->addSeconds(AutoPublishSite::retryWindowSeconds()));

                return;
            }

            self::put($siteId, self::start(CarbonImmutable::now(), $current->last, $current->userId));
        });
    }

    /** Still settling: the last change is younger than the debounce and the first younger than the longest wait. */
    public function settling(): bool
    {
        $now = CarbonImmutable::now();

        return $this->last->greaterThan($now->subSeconds(CmsSettings::autoPublishDebounceSeconds()))
            && $this->first->greaterThan($now->subSeconds(CmsSettings::autoPublishMaxWaitSeconds()));
    }

    /** Seconds until the burst may have settled or has waited as long as it may, whichever comes first; at least 1. */
    public function secondsToSettle(): int
    {
        $settles = min(
            $this->last->addSeconds(CmsSettings::autoPublishDebounceSeconds()),
            $this->first->addSeconds(CmsSettings::autoPublishMaxWaitSeconds()),
        );

        return max(1, (int) ceil(CarbonImmutable::now()->diffInSeconds($settles, false)));
    }

    /** Seconds until the next try to start the publish may be made; 0 when it may be made now (or none was stored). */
    public function secondsToNextAttempt(): int
    {
        if ($this->nextAttempt === null) {
            return 0;
        }

        return max(0, (int) ceil(CarbonImmutable::now()->diffInSeconds($this->nextAttempt, false)));
    }

    /**
     * Serializes the reads and writes of one site's burst (a change recorded by a web request, the job counting a failure or
     * ending the burst), so none overwrites another's. It waits longer than the lock lives, so a lock left by a crashed
     * process is had at last; the section never runs without it. A lock that still cannot be had throws
     * {@see LockTimeoutException}: the job then fails and is tried again by the queue.
     *
     * @template T
     *
     * @param  Closure(): T  $section
     * @return T
     *
     * @throws LockTimeoutException
     */
    private static function locked(int $siteId, Closure $section): mixed
    {
        return Cache::lock(self::CACHE_KEY . 'lock.' . $siteId, self::LOCK_SECONDS)->block(self::LOCK_SECONDS + 2, $section);
    }

    private static function start(CarbonImmutable $first, CarbonImmutable $last, ?int $userId): self
    {
        return new self((string) Str::ulid(), $first, $last, $userId);
    }

    private static function doneKey(int $siteId): string
    {
        return self::CACHE_KEY . 'done.' . $siteId;
    }

    private static function put(int $siteId, self $burst): void
    {
        Cache::put(self::CACHE_KEY . $siteId, [
            'id' => $burst->id,
            'first' => $burst->first->format('Y-m-d\TH:i:s.uP'),
            'last' => $burst->last->format('Y-m-d\TH:i:s.uP'),
            'user' => $burst->userId,
            'failures' => $burst->failures,
            'next' => $burst->nextAttempt?->format('Y-m-d\TH:i:s.uP'),
        ], now()->addDay());
    }
}
