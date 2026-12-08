<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Application\Dto\Cms\SavedPage;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\Message;
use App\Domain\Cms\RevisionSource;
use App\Domain\Cms\RevisionStatus;
use App\Domain\CQRS\Cms\PageContent;
use App\Domain\CQRS\Cms\PageRevisions;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\PageRevision;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Database\ConnectionInterface;
use LogicException;

#[HandlesCommand(ProposePageRevisionCommand::class)]
final readonly class ProposePageRevisionCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private PageContent $content,
        private PageRevisions $revisions,
    ) {}

    /** @throws InvalidPageContent */
    public function handle(CommandInterface $command): SavedPage
    {
        if ( ! $command instanceof ProposePageRevisionCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        $refused = array_diff(array_keys($command->changes), PageRevisions::PROPOSABLE);

        if ($refused !== []) {
            throw new InvalidPageContent([new Message('problems.proposal.fieldsRefused', [
                'allowed' => implode(', ', PageRevisions::PROPOSABLE),
                'refused' => implode(', ', array_map(strval(...), $refused)),
            ])]);
        }

        return $this->db->transaction(function () use ($command): SavedPage {
            $page = Page::query()->lockForUpdate()->findOrFail($command->pageId);

            if (array_key_exists('slug', $command->changes) && $command->changes['slug'] !== $page->slug && ($page->is_published || $page->isHomeOfASite())) {
                throw new InvalidPageContent([new Message('problems.proposal.slugLocked')]);
            }

            $changes = $this->content->check($command->changes, $page);
            $pending = $this->revisions->pending($page, lock: true);
            // A later proposal continues from the pending one, the first from the live page.
            $proposed = [...($pending ?? $page)->only(PageRevisions::PROPOSABLE), ...$changes];

            // A slug the pending revision took while the page was not live stays behind once the page is: a live address must not move.
            if ( ! array_key_exists('slug', $changes) && ($page->is_published || $page->isHomeOfASite())) {
                $proposed['slug'] = $page->slug;
            }

            if ($this->revisions->same($proposed, $page->only(PageRevisions::PROPOSABLE))) {
                $pending?->update(['status' => RevisionStatus::Rejected]);

                return new SavedPage($page->id, null);
            }

            if ($pending instanceof PageRevision && $this->revisions->same($proposed, $pending->only(PageRevisions::PROPOSABLE))) {
                return new SavedPage($page->id, null);
            }

            $revision = $pending ?? new PageRevision();
            // What a proposal cannot change follows the live page, so the revision is a whole snapshot.
            $revision->fill([
                ...$page->only(PageRevisions::SNAPSHOT),
                ...$proposed,
                'page_id' => $page->id,
                'user_id' => $command->author->id,
                'assistant' => $command->assistant,
                'source' => RevisionSource::Assistant,
                'status' => RevisionStatus::Pending,
                'decided_by' => null,
            ]);
            $revision->created_at = now();
            $revision->save();

            return new SavedPage($page->id, $revision->id, true);
        });
    }
}
