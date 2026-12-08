<?php

declare(strict_types=1);

namespace App\Infrastructure\Console\Commands;

use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\PublishTrigger;
use App\Domain\CQRS\Cms\CurrentPublish;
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
    protected $signature = 'cms:prune-public-media {--days=7 : How long to keep files the site no longer references}';

    protected $description = 'Delete site media (/_cms/) that no recent build references.';

    public function handle(PublicMediaStore $media, CurrentPublish $publishes): int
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

        // A site rolled back serves an older build: the files its export referenced stay.
        foreach ($anchors->keys() as $siteId) {
            $live = $publishes->rollback($siteId) === null ? null : $publishes->live($siteId)?->started_at;

            if ($live !== null && $live->lessThan($anchors[$siteId])) {
                $anchors[$siteId] = CarbonImmutable::parse($live);
            }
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
