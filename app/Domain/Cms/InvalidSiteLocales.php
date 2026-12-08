<?php

declare(strict_types=1);

namespace App\Domain\Cms;

use RuntimeException;

/** The languages of a site cannot be saved; `problems` are the reasons shown in the admin. */
final class InvalidSiteLocales extends RuntimeException
{
    /** @param  list<Message>  $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(Message::encode(...$problems));
    }
}
