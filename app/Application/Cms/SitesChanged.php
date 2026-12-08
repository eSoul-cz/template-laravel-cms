<?php

declare(strict_types=1);

namespace App\Application\Cms;

/**
 * Content that a site's export may show changed (`ContentChanges::touch()`), with `DEPLOY_SCHEME=auto`: the sites are
 * published once the burst of changes settles (ADR-0010 Decision 9).
 */
final readonly class SitesChanged
{
    /**
     * @param  list<int>  $siteIds
     * @param  int|null  $userId  who changed it, when someone signed in did
     */
    public function __construct(
        public array $siteIds,
        public ?int $userId,
    ) {}
}
