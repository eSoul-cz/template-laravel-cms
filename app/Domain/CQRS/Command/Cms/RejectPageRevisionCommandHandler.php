<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Application\Dto\Cms\SavedPage;
use App\Domain\Cms\Message;
use App\Domain\Cms\PageRevisionNotRestorable;
use App\Domain\Cms\RevisionStatus;
use App\Infrastructure\Models\PageRevision;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Database\ConnectionInterface;
use LogicException;

#[HandlesCommand(RejectPageRevisionCommand::class)]
final readonly class RejectPageRevisionCommandHandler implements CommandHandlerInterface
{
    public function __construct(private ConnectionInterface $db) {}

    /** @throws PageRevisionNotRestorable */
    public function handle(CommandInterface $command): SavedPage
    {
        if ( ! $command instanceof RejectPageRevisionCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        return $this->db->transaction(function () use ($command): SavedPage {
            $revision = PageRevision::query()->lockForUpdate()->findOrFail($command->revisionId);

            if ($revision->status !== RevisionStatus::Pending) {
                throw new PageRevisionNotRestorable(new Message('problems.revision.notPending'));
            }

            $revision->update(['status' => RevisionStatus::Rejected, 'decided_by' => $command->decider->id]);

            return new SavedPage($revision->page_id, null);
        });
    }
}
