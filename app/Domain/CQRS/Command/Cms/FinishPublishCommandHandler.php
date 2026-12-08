<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Application\Cms\PublishFinished;
use App\Application\Dto\Cms\PublishOutcome;
use App\Domain\Cms\Message;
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
        $base = $this->unstable($command);
        $note = $late ? $this->late($base, $command->message) : $base;

        // The publisher repeats a callback it got no answer to: the same result again changes nothing and tells nobody twice.
        if ($late && $publish->status === $status && $this->recorded($publish, $note, $base, $command->message)) {
            return new PublishOutcome($publish->id, $publish->status, $publish->messageText(), $publish->build_ref);
        }

        $publish->update([
            'status' => $status,
            'build_url' => $command->buildUrl ?? $publish->build_url,
            'release' => $command->release ?? $publish->release,
            'content_hash' => $command->contentHash ?? $publish->content_hash,
            'message' => $command->message,
            ...Publish::noteColumns($note),
            'finished_at' => now(),
        ]);

        event(new PublishFinished($publish->id));

        return new PublishOutcome($publish->id, $publish->status, $publish->messageText(), $publish->build_ref);
    }

    /** What the domain says of a build that finished unstable, with the build's own message; null for any other result. */
    private function unstable(FinishPublishCommand $command): ?Message
    {
        if ( ! $command->unstable) {
            return null;
        }

        return $command->message === null || $command->message === ''
            ? new Message('admin.labels.publish.unstable')
            : new Message('admin.labels.publish.unstableWith', ['message' => $command->message]);
    }

    /** The note of a result that arrived after the publish had ended: it holds what the result said. */
    private function late(?Message $base, ?string $message): Message
    {
        $said = $base ?? ($message === null || $message === '' ? null : $message);

        return $said === null
            ? new Message('admin.labels.publish.late')
            : new Message('admin.labels.publish.lateWith', ['message' => $said]);
    }

    /** Whether the publish already holds this result: the same note, or the result as it is recorded when it is not late. */
    private function recorded(Publish $publish, ?Message $note, ?Message $base, ?string $message): bool
    {
        $held = $publish->note();

        return Message::same($held, $note) || (Message::same($held, $base) && (string) $publish->message === (string) $message);
    }
}
