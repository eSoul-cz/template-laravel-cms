<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Domain\Cms\RollbackRefused;
use App\Infrastructure\Models\User;
use Esoul\Cqrs\Contracts\CommandInterface;

/**
 * An administrator switches a site back to an earlier release (ADR-0010 Decision 7). The attempt is a row of the history,
 * successful or not; a successful rollback pauses automatic publishing of the site until an administrator resumes it
 * ({@see ResumeAutoPublishCommand}). Refusals throw {@see RollbackRefused}; a user who is not an administrator is refused.
 *
 * @implements CommandInterface<int> the id of the history row
 */
final readonly class RollBackSiteCommand implements CommandInterface
{
    public function __construct(public User $user, public int $siteId, public string $release) {}
}
