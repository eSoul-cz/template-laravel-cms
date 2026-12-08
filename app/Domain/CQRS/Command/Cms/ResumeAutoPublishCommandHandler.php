<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Infrastructure\Models\Site;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;

#[HandlesCommand(ResumeAutoPublishCommand::class)]
final readonly class ResumeAutoPublishCommandHandler implements CommandHandlerInterface
{
    /** @throws AuthorizationException */
    public function handle(CommandInterface $command): null
    {
        if ( ! $command instanceof ResumeAutoPublishCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        if ( ! $command->user->is_admin) {
            throw new AuthorizationException('Only an administrator resumes automatic publishing.');
        }

        Site::query()->findOrFail($command->siteId)->update(['auto_publish_paused' => false]);

        return null;
    }
}
