<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Cms;

/** A page on one site: its order there, whether the site's menu lists it and whether it is the site's home page. */
final readonly class Placement
{
    public function __construct(
        public int $sort,
        public bool $inMenu,
        public bool $isHome,
    ) {}
}
