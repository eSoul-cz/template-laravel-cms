<?php

declare(strict_types=1);

namespace App\Domain\Cms;

use RuntimeException;

/**
 * The content of a page is not valid: a text over its maximum length, a slug that is malformed or used by another page,
 * a change a caller may not make, or blocks that do not match the block catalogue. `problems` say what and where; nothing
 * was stored.
 */
final class InvalidPageContent extends RuntimeException
{
    /** @param  list<Message>  $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(Message::encode(...$problems));
    }
}
