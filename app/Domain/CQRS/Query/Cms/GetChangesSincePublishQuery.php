<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Cms;

use App\Application\Dto\Cms\PageChange;
use Esoul\Cqrs\Contracts\QueryInterface;

/**
 * The pages of a site whose accepted changes reached (or would reach) it since its last successful publish started (the
 * build reads the export at its start), newest first, with the sources of the revisions, so that a person sees what an
 * assistant changed before publishing. Without a successful publish every published page of the site that is not deleted
 * counts. A page deleted since the publish is listed as deleted. Not listed: pending revisions (not accepted yet), pages that
 * are not published and were not at the last publish either, such as a draft page an assistant created, because the export
 * leaves them out, and pages that left the site (the export's hash still shows the change).
 *
 * @implements QueryInterface<list<PageChange>>
 */
final readonly class GetChangesSincePublishQuery implements QueryInterface
{
    public function __construct(public int $siteId) {}
}
