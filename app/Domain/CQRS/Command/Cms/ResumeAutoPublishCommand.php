<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Infrastructure\Models\User;
use Esoul\Cqrs\Contracts\CommandInterface;

/**
 * An administrator ends the pause of automatic publishing that a rollback set ({@see RollBackSiteCommand}); the caller
 * then publishes the current content, which replaces the rolled back release. A user who is not an administrator is refused.
 *
 * @implements CommandInterface<null>
 */
final readonly class ResumeAutoPublishCommand implements CommandInterface
{
    public function __construct(public User $user, public int $siteId) {}
}
