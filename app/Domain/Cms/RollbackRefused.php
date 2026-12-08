<?php

declare(strict_types=1);

namespace App\Domain\Cms;

use RuntimeException;

/**
 * A site was not rolled back; the message is technical (the publisher's answer), the admin words it by `reason`. The wording
 * the domain owns, where `reason` alone does not say enough (`Unsupported`), is `detail`.
 */
final class RollbackRefused extends RuntimeException
{
    public function __construct(
        public readonly RollbackRefusal $reason,
        string $message = '',
        public readonly ?Message $detail = null,
    ) {
        parent::__construct($detail === null ? $message : Message::encode($detail));
    }
}
