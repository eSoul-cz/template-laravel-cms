<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Application\Dto\Cms\SavedPage;
use App\Domain\Cms\PageRevisionNotRestorable;
use App\Infrastructure\Models\User;
use Esoul\Cqrs\Contracts\CommandInterface;

/**
 * A person rejects the pending revision of an assistant; the page is not touched and the revision stays in the history as
 * rejected. Throws {@see PageRevisionNotRestorable} when the revision is not pending.
 *
 * @implements CommandInterface<SavedPage>
 */
final readonly class RejectPageRevisionCommand implements CommandInterface
{
    public function __construct(
        public int $revisionId,
        public User $decider,
    ) {}
}
