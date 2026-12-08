<?php

declare(strict_types=1);

namespace App\Application\Dto\Cms;

use Carbon\CarbonInterface;

/** One row of the page list: what a person sees in the admin table. */
final readonly class PageSummary
{
    /** @param  list<int>  $siteIds  the sites the page is on */
    public function __construct(
        public int $id,
        public string $title,
        public string $slug,
        public bool $isPublished,
        /** The home page of the listed site, or of any site when the list is not of one site. */
        public bool $isHome,
        public ?CarbonInterface $updatedAt,
        public bool $hasPendingRevision = false,
        public array $siteIds = [],
    ) {}
}
