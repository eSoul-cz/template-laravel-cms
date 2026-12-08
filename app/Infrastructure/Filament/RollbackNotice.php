<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament;

use App\Application\Cms\CmsSettings;
use App\Domain\Cms\DeployScheme;
use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\PublishTrigger;
use App\Domain\CQRS\Cms\CurrentPublish;
use App\Infrastructure\Filament\Pages\PublishWebsite;
use App\Infrastructure\Models\Publish;
use App\Infrastructure\Models\Site;
use Illuminate\Contracts\View\View;

/**
 * The notice of a site that serves a rolled back release (ADR-0010 Decision 7): on the Publish page in the site's section,
 * and as a banner above every other page of the admin for the sites in view. With `DEPLOY_SCHEME=auto` it says that automatic
 * publishing is paused until an administrator resumes it; with `manual`, that the next publish replaces the release.
 */
final class RollbackNotice
{
    /** @return array{heading: string, description: string}|null */
    public static function of(Site $site): ?array
    {
        $rollback = app(CurrentPublish::class)->rollback($site->id);

        if ($rollback === null) {
            return null;
        }

        $rollback->loadMissing('user');
        $paused = CmsSettings::deployScheme() === DeployScheme::Auto && $site->auto_publish_paused;
        $known = $rollback->status === PublishStatus::Success;
        $format = [
            'site' => $site->name,
            'release' => (string) $rollback->release,
            'time' => $rollback->finished_at?->format('Y-m-d H:i') ?? '',
            'user' => $rollback->user->name ?? '',
        ];
        $when = match (true) {
            $known && $rollback->user === null => langText('admin.publish.rollbackNotice.when', format: $format),
            $known => langText('admin.publish.rollbackNotice.whenBy', format: $format),
            $rollback->user === null => langText('admin.publish.rollbackNotice.whenUnknown', format: $format),
            default => langText('admin.publish.rollbackNotice.whenUnknownBy', format: $format),
        };
        $heading = match (true) {
            $known && $paused => langText('admin.publish.rollbackNotice.headingPaused', format: $format),
            $known => langText('admin.publish.rollbackNotice.heading', format: $format),
            $paused => langText('admin.publish.rollbackNotice.headingUnknownPaused', format: $format),
            default => langText('admin.publish.rollbackNotice.headingUnknown', format: $format),
        };

        return [
            'heading' => $heading,
            'description' => $when . ' ' . ($paused
                ? langText('admin.publish.rollbackNotice.followPaused')
                : langText('admin.publish.rollbackNotice.followManual')),
        ];
    }

    /** The banner above the admin's pages: the sites in view that serve a rolled back release; nothing on the Publish page. */
    public static function banner(): ?View
    {
        if (request()->routeIs(PublishWebsite::getRouteName())) {
            return null;
        }

        // Only sites that were ever rolled back are looked at, so a page load costs one query in the common case.
        $rolledBack = Publish::query()->where('trigger', PublishTrigger::Rollback)->whereIn('status', [PublishStatus::Success, PublishStatus::Unknown])->distinct()->pluck('site_id')
            ->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)->all();

        if ($rolledBack === []) {
            return null;
        }

        $notices = CmsAdmin::sites()
            ->filter(static fn (Site $site): bool => in_array($site->id, $rolledBack, true))
            ->map(static fn (Site $site): ?array => self::of($site))
            ->filter()
            ->values()
            ->all();

        return $notices === [] ? null : view('filament.cms.rollback-banner', ['notices' => $notices, 'publishUrl' => PublishWebsite::getUrl()]);
    }
}
