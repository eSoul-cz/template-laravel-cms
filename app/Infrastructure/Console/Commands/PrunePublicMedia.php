<?php

declare(strict_types=1);

namespace App\Infrastructure\Console\Commands;

use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\PublishTrigger;
use App\Infrastructure\Models\Publish;
use App\Infrastructure\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Cleans /_cms/ (disk `cms-public`), the one media library of every site. Every export refreshes the mtime of the files it
 * references, so a file older than the start of a successful publish of a site was not used by any later build of that
 * site. The anchor of a site is its last successful publish older than `--days`, and the oldest anchor of the sites is the
 * limit: files that dropped out of every site by then are deleted. A page opened before a deploy keeps its images for at
 * least `--days` days, and the images of a deployed site are never deleted (it was built from an export made after its
 * publish). While a site has no such publish nothing is pruned: it may be live from a build whose result never arrived, and
 * its files may be older than the others' anchors. Scheduled daily by CmsServiceProvider.
 */
final class PrunePublicMedia extends Command
{
    /** The releases a publisher keeps (`publish-build.sh`): the live one and two to roll back to. */
    private const int KEPT_RELEASES = 3;

    protected $signature = 'cms:prune-public-media {--days=7 : How long to keep files the site no longer references}';

    protected $description = 'Delete site media (/_cms/) that no recent build references.';

    public function handle(PublicMediaStore $media): int
    {
        $days = (int) $this->option('days');

        if ($days < 1) {
            $this->error('--days must be at least 1.');

            return self::FAILURE;
        }

        // The latest old enough successful build of each site, then the oldest of them. A rollback is no build.
        $anchors = Publish::query()
            ->where('status', PublishStatus::Success)
            ->where('trigger', '!=', PublishTrigger::Rollback)
            ->where('started_at', '<=', now()->subDays($days))
            ->groupBy('site_id')
            ->selectRaw('site_id, max(started_at) as anchor')
            ->pluck('anchor', 'site_id')
            ->map(static fn (mixed $anchor): ?CarbonImmutable => is_string($anchor) ? CarbonImmutable::parse($anchor) : null)
            ->filter();

        // The site can be rolled back to any release its publisher keeps (ADR-0010 Decision 7): the newest three, and the
        // active and the previous one, which after a rollback can be older. The files the builds of those releases exported
        // stay. A release shared by several publishes counts from the first of them.
        $blocked = [];

        foreach ($anchors->keys() as $siteId) {
            $successful = Publish::query()->where('site_id', $siteId)->where('status', PublishStatus::Success)->whereNotNull('release');
            // What was live last and before it: builds and rollbacks (also one whose outcome is not known) in the order they happened.
            $liveAndPrevious = Publish::query()->where('site_id', $siteId)->whereIn('status', [PublishStatus::Success, PublishStatus::Unknown])
                ->whereNotNull('release')->orderByDesc('id')->pluck('release')->map(static fn (mixed $release): string => is_string($release) ? $release : '')->unique()->take(2)->all();
            $builds = (clone $successful)
                ->where('trigger', '!=', PublishTrigger::Rollback)
                ->groupBy('release')
                ->selectRaw('release, min(started_at) as started')
                ->orderByDesc('release')
                ->get();
            $kept = $builds->filter(static fn (Publish $build, int $index): bool => $index < self::KEPT_RELEASES || in_array($build->release, $liveAndPrevious, true))
                ->map(static fn (Publish $build): ?CarbonImmutable => is_string($build->getAttribute('started')) ? CarbonImmutable::parse($build->getAttribute('started')) : null)
                ->filter()
                ->min();

            // A release the site may serve whose build the history does not hold (a rollback to it, a build marked failed
            // by the timeout): the time its files were exported is not known, so nothing of the site is pruned.
            if (array_diff($liveAndPrevious, $builds->map(static fn (Publish $build): string => (string) $build->release)->all()) !== []) {
                $blocked[] = $siteId;

                continue;
            }

            if ($kept instanceof CarbonImmutable && $kept->lessThan($anchors[$siteId])) {
                $anchors[$siteId] = $kept;
            }
        }

        if ($blocked !== []) {
            $this->info('A live or previous release of ' . Site::query()->whereKey($blocked)->orderBy('key')->pluck('key')->implode(', ') . ' has no successful build in the history, nothing to prune.');

            return self::SUCCESS;
        }

        $unanchored = Site::query()->whereKeyNot($anchors->keys()->all())->orderBy('key')->pluck('key');

        if ($unanchored->isNotEmpty()) {
            $this->info("No successful publish older than {$days} days of {$unanchored->implode(', ')}, nothing to prune.");

            return self::SUCCESS;
        }

        $anchor = $anchors->min();

        if ( ! $anchor instanceof CarbonImmutable) {
            $this->info('There is no site, nothing to prune.');

            return self::SUCCESS;
        }

        $deleted = $media->prune($anchor);
        $this->info("Deleted {$deleted} file(s) unused since {$anchor->toIso8601String()}.");

        return self::SUCCESS;
    }
}
