<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Cms;

use App\Application\Dto\Cms\PublishOverview;
use Esoul\Cqrs\Contracts\QueryInterface;

/**
 * The state of a site on the Publish page: the publish in progress, the last successful one, whether its content changed
 * after it, and, when asked for and while nothing is running, what blocks a publish. Building the export reads every media
 * file, so the cheap callers leave it out: they compare the time of the site's last change with the start of its last
 * successful publish, while `withProblems` compares the hash of the export with the hash that publish built.
 *
 * @implements QueryInterface<PublishOverview>
 */
final readonly class GetPublishOverviewQuery implements QueryInterface
{
    public function __construct(
        public int $siteId,
        public bool $withProblems = false,
    ) {}
}
