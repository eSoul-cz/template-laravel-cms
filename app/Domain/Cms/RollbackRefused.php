<?php

declare(strict_types=1);

namespace App\Domain\Cms;

use RuntimeException;

/** A site was not rolled back; the message is technical (the publisher's answer), the admin words it by `reason`. */
final class RollbackRefused extends RuntimeException
{
    public function __construct(public readonly RollbackRefusal $reason, string $message)
    {
        parent::__construct($message);
    }
}
