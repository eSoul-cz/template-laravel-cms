<?php

declare(strict_types=1);

namespace App\Domain\Cms;

use RuntimeException;

/** A page revision cannot be restored now, for example because another page took its slug since; `problem` says why. */
final class PageRevisionNotRestorable extends RuntimeException
{
    public function __construct(public readonly Message $problem)
    {
        parent::__construct(Message::encode($problem));
    }
}
