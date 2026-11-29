<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Application\Dto\Cms\SavedPage;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\PageRevisionNotRestorable;
use App\Domain\Cms\RevisionSource;
use App\Domain\Cms\RevisionStatus;
use App\Domain\CQRS\Cms\PageRevisions;
use App\Domain\CQRS\Cms\PageWriter;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\PageRevision;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandBusInterface;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Database\ConnectionInterface;
use LogicException;

#[HandlesCommand(RestorePageRevisionCommand::class)]
final readonly class RestorePageRevisionCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private CommandBusInterface $commandBus,
        private PageWriter $writer,
        private PageRevisions $revisions,
    ) {}

    /**
     * @throws InvalidPageContent the content is checked as it is now
     * @throws PageRevisionNotRestorable
     */
    public function handle(CommandInterface $command): SavedPage
    {
        if ( ! $command instanceof RestorePageRevisionCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        $revision = PageRevision::query()->findOrFail($command->revisionId);

        if ($revision->status === RevisionStatus::Pending) {
            throw new PageRevisionNotRestorable('This revision waits for approval: accept or reject it instead.');
        }

        $this->revisions->assertSlugAvailable($revision);

        return $command->source === RevisionSource::Assistant
            ? $this->propose($command, $revision)
            : $this->write($command, $revision);
    }

    private function propose(RestorePageRevisionCommand $command, PageRevision $revision): SavedPage
    {
        if ($command->author === null) {
            throw new LogicException('An assistant restores a revision for a user.');
        }

        if (Page::query()->whereKey($revision->page_id)->doesntExist()) {
            throw new PageRevisionNotRestorable('The page of this revision is deleted; an assistant does not bring deleted pages back.');
        }

        return $this->commandBus->dispatch(new ProposePageRevisionCommand(
            $revision->page_id,
            $revision->only(PageRevisions::PROPOSABLE),
            $command->author,
            $command->assistant,
        ));
    }

    private function write(RestorePageRevisionCommand $command, PageRevision $revision): SavedPage
    {
        return $this->db->transaction(function () use ($command, $revision): SavedPage {
            $page = Page::withTrashed()->lockForUpdate()->findOrFail($revision->page_id);
            $wasTrashed = $page->trashed();

            if ($wasTrashed) {
                $page->restore();
            }

            $saved = $this->writer->save($page, $revision->only(PageRevisions::SNAPSHOT), $command->source, $command->author);

            // Bringing a deleted page back is a change even when the content is the same as before.
            if ($saved->revisionId === null && $wasTrashed) {
                return new SavedPage($page->id, $this->revisions->record($page->refresh(), $command->source, $command->author)->id);
            }

            return $saved;
        });
    }
}
