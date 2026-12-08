<?php

declare(strict_types=1);

namespace App\Application\Cms;

/** A site's build reported the result of a publish (its callback). */
final readonly class PublishFinished
{
    public function __construct(public int $publishId) {}
}
