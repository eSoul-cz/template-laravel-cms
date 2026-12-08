<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Domain\Cms\InvalidSharedBlock;
use Esoul\Cqrs\Contracts\CommandInterface;

/**
 * Deletes (softly) one language variant of a shared block. The last variant of a shared block that a page uses is refused
 * with the list of those pages ({@see InvalidSharedBlock}): the pages would lose content. Another variant can go, its pages
 * fall back to the default language's variant.
 *
 * @implements CommandInterface<null>
 */
final readonly class DeleteSharedBlockCommand implements CommandInterface
{
    public function __construct(public int $sharedBlockId) {}
}
