<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Application\Dto\Cms\PublishOutcome;
use App\Domain\Cms\PublishBlocked;
use App\Domain\Cms\PublishTrigger;
use App\Infrastructure\Models\User;
use Esoul\Cqrs\Contracts\CommandInterface;

/**
 * Publishes a site: the Publish button, Rebuild now, or an automatic publish after content changes. Checks the site's content
 * and configuration, asks its build to build it and records the publish. Throws {@see PublishBlocked} when a publish cannot
 * start; a build server that fails leaves a failed publish, which is the outcome.
 *
 * @implements CommandInterface<PublishOutcome>
 */
final readonly class StartPublishCommand implements CommandInterface
{
    /** @param  User|null  $user  who published, or whose change an automatic publish publishes (null: not known) */
    public function __construct(
        public ?User $user,
        public int $siteId,
        public PublishTrigger $trigger = PublishTrigger::Manual,
    ) {}
}
