<?php

declare(strict_types=1);

namespace App\Application\Dto\Cms;

use App\Domain\Cms\Message;
use Carbon\CarbonInterface;

/** What the Publish page shows of a site: its running publish, the last successful one and whether content waits for a publish. */
final readonly class PublishOverview
{
    public function __construct(
        public int $siteId,
        public string $siteKey,
        public string $siteName,
        public ?int $currentId,
        public ?CarbonInterface $currentStartedAt,
        public ?CarbonInterface $lastPublishedAt,
        public ?string $lastPublishedBy,
        public bool $hasUnpublishedChanges,
        /** @var list<Message> Why the content cannot be published now; empty when it can, or when a publish is running. */
        public array $problems,
        /** @var list<string> The env variables the site misses to be published (CMS_SITE_<KEY>_…). */
        public array $missingConfiguration = [],
    ) {}
}
