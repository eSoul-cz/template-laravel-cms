<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Cms;

use App\Application\Dto\Cms\PendingRevision;
use Esoul\Cqrs\Contracts\QueryInterface;

/**
 * Proposals of an assistant that wait for a person to accept or reject them, newest first, of pages that are not deleted:
 * of the pages on one site, or of every page when `siteId` is null. They are not changes of the site and not unpublished
 * changes.
 *
 * @implements QueryInterface<list<PendingRevision>>
 */
final readonly class GetPendingRevisionsQuery implements QueryInterface
{
    public function __construct(public ?int $siteId = null) {}
}
