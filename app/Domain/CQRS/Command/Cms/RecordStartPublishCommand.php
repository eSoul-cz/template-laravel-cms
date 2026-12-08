<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use Esoul\Cqrs\Contracts\CommandInterface;

/**
 * A publisher built its site when it started (a code deploy, ADR-0010 Decision 2) and reports the result: recorded as a
 * finished publish with the trigger `start`. Returns the id of the publish.
 *
 * @implements CommandInterface<int>
 */
final readonly class RecordStartPublishCommand implements CommandInterface
{
    public function __construct(
        public int $siteId,
        public bool $success,
        public ?string $contentHash,
        public ?string $release,
        public ?string $message,
    ) {}
}
