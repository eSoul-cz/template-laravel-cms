<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Cms;

use App\Application\Cms\ContentChanges;
use App\Application\Cms\SiteSecrets;
use App\Application\Contract\Cms\BuildTrigger;
use App\Application\Dto\Cms\PublishOverview;
use App\Domain\CQRS\Cms\CurrentPublish;
use App\Domain\CQRS\Command\Cms\StartPublishCommandHandler;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\SharedBlock;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Esoul\Cqrs\Attributes\HandlesQuery;
use Esoul\Cqrs\Contracts\QueryBusInterface;
use Esoul\Cqrs\Contracts\QueryHandlerInterface;
use Esoul\Cqrs\Contracts\QueryInterface;
use LogicException;

#[HandlesQuery(GetPublishOverviewQuery::class)]
final readonly class GetPublishOverviewQueryHandler implements QueryHandlerInterface
{
    public function __construct(
        private CurrentPublish $publishes,
        private QueryBusInterface $queryBus,
        private SiteSecrets $secrets,
        private BuildTrigger $builds,
    ) {}

    public function handle(QueryInterface $query): PublishOverview
    {
        if ( ! $query instanceof GetPublishOverviewQuery) {
            throw new LogicException('Unsupported query: ' . $query::class);
        }

        $site = Site::query()->findOrFail($query->siteId);
        $current = $this->publishes->get($site->id);
        $last = $this->publishes->lastSuccessful($site->id);
        $changedAt = $this->lastChangedAt($site);
        $lastStartedAt = $last?->started_at;
        // Content changed after the last successful build started (the build reads the export at its start).
        $changed = $changedAt !== null && ($lastStartedAt === null || $changedAt->greaterThan($lastStartedAt));
        $problems = [];

        if ($query->withProblems && $current === null) {
            $export = $this->queryBus->execute(new ExportContentQuery($site->id));
            $problems = $export->problems;

            // The export decides: a change that the site does not show (a draft saved, a page moved back) is no change.
            if ($last?->content_hash !== null && $problems === []) {
                $changed = $export->payload['contentHash'] !== $last->content_hash;
            }
        }

        return new PublishOverview(
            siteId: $site->id,
            siteKey: $site->key,
            siteName: $site->name,
            currentId: $current?->id,
            currentStartedAt: $current?->started_at,
            lastPublishedAt: $last === null ? null : ($last->finished_at ?? $last->started_at),
            lastPublishedBy: $last?->user?->name,
            hasUnpublishedChanges: $changed,
            problems: $problems,
            missingConfiguration: [...$this->secrets->missing($site->key, StartPublishCommandHandler::SITE_VARIABLES), ...$this->builds->missingConfiguration($site->key)],
        );
    }

    /**
     * Empty cache (new deploy, cleared cache): estimated from the latest `updated_at` of the site, its settings and the pages
     * it shows or showed. A draft page and a pending revision (which never touches `pages`) are no change of the site.
     */
    private function lastChangedAt(Site $site): ?CarbonImmutable
    {
        $cached = ContentChanges::cachedAt($site->id);

        if ($cached instanceof CarbonImmutable) {
            return $cached;
        }

        // The shared blocks the site's pages include change the site too (deleting one sets its `updated_at` as well).
        $sharedKeys = Page::query()->onSite($site->id)->pluck('blocks')
            ->flatMap(static fn (mixed $blocks): array => SharedBlock::keysIn(is_array($blocks) ? $blocks : null))
            ->unique()->values()->all();

        $latest = collect([
            Page::withTrashed()->onSite($site->id)->affectingTheSite()->max('updated_at'),
            SiteSetting::query()->where('site_id', $site->id)->max('updated_at'),
            $sharedKeys === [] ? null : SharedBlock::withTrashed()->whereIn('translation_key', $sharedKeys)->max('updated_at'),
            $site->updated_at?->toDateTimeString(),
        ])
            ->filter(static fn (mixed $value): bool => is_string($value))
            ->map(static fn (string $value): CarbonImmutable => CarbonImmutable::parse($value))
            ->max();

        return $latest instanceof CarbonImmutable ? $latest : null;
    }
}
