<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Cms;

use App\Application\Dto\Cms\PageSummary;
use Esoul\Cqrs\Contracts\QueryInterface;

/**
 * The pages that are not deleted, drafts included: of one site in its order (`sort` on the site, then id), or of every site
 * by id when `siteId` is null.
 *
 * @implements QueryInterface<list<PageSummary>>
 */
final readonly class ListPagesQuery implements QueryInterface
{
    public function __construct(public ?int $siteId = null) {}
}
