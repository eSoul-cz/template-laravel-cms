<?php

declare(strict_types=1);

namespace App\Domain\Cms;

use RuntimeException;

/** A shared block cannot be written or deleted; `problems` are the reasons shown in the admin. */
final class InvalidSharedBlock extends RuntimeException
{
    /** @param  list<Message>  $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(Message::encode(...$problems));
    }
}
