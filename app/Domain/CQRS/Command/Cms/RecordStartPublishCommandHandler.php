<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Application\Cms\PublishFinished;
use App\Domain\Cms\PublishStatus;
use App\Domain\Cms\PublishTrigger;
use App\Infrastructure\Models\Publish;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use LogicException;

#[HandlesCommand(RecordStartPublishCommand::class)]
final readonly class RecordStartPublishCommandHandler implements CommandHandlerInterface
{
    public function handle(CommandInterface $command): int
    {
        if ( ! $command instanceof RecordStartPublishCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        $publish = Publish::query()->create([
            'site_id' => $command->siteId,
            'status' => $command->success ? PublishStatus::Success : PublishStatus::Failed,
            'trigger' => PublishTrigger::Start,
            'content_hash' => $command->contentHash,
            'release' => $command->release,
            'message' => $command->message,
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        event(new PublishFinished($publish->id));

        return $publish->id;
    }
}
