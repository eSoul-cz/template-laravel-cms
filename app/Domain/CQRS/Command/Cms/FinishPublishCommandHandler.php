<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Application\Cms\PublishFinished;
use App\Application\Dto\Cms\PublishOutcome;
use App\Domain\Cms\PublishStatus;
use App\Infrastructure\Models\Publish;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use LogicException;

#[HandlesCommand(FinishPublishCommand::class)]
final readonly class FinishPublishCommandHandler implements CommandHandlerInterface
{
    public function handle(CommandInterface $command): PublishOutcome
    {
        if ( ! $command instanceof FinishPublishCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        $publish = Publish::query()->findOrFail($command->publishId);

        // A late result of a publish already ended by the timeout or by an admin: the real result is recorded
        // with a note.
        $late = $publish->status->isFinished();
        $status = $command->success ? PublishStatus::Success : PublishStatus::Failed;
        $message = $late ? trim('Result arrived after the publish had been ended. ' . $command->message) : $command->message;

        // The publisher repeats a callback it got no answer to: the same result again changes nothing and tells nobody twice.
        if ($late && $publish->status === $status && in_array((string) $publish->message, [(string) $message, (string) $command->message], true)) {
            return new PublishOutcome($publish->id, $publish->status, $publish->message, $publish->build_ref);
        }

        $publish->update([
            'status' => $status,
            'build_url' => $command->buildUrl ?? $publish->build_url,
            'release' => $command->release ?? $publish->release,
            'content_hash' => $command->contentHash ?? $publish->content_hash,
            'message' => $message,
            'finished_at' => now(),
        ]);

        event(new PublishFinished($publish->id));

        return new PublishOutcome($publish->id, $publish->status, $publish->message, $publish->build_ref);
    }
}
