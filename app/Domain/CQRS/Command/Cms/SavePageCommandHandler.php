<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Application\Dto\Cms\SavedPage;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\RevisionSource;
use App\Domain\CQRS\Cms\PageWriter;
use App\Infrastructure\Models\Page;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Database\ConnectionInterface;
use LogicException;

#[HandlesCommand(SavePageCommand::class)]
final readonly class SavePageCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private PageWriter $writer,
    ) {}

    /** @throws InvalidPageContent */
    public function handle(CommandInterface $command): SavedPage
    {
        if ( ! $command instanceof SavePageCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        if ($command->source === RevisionSource::Assistant) {
            throw new LogicException('An assistant creates draft pages and proposes revisions; it never saves a page.');
        }

        return $this->db->transaction(fn (): SavedPage => $this->writer->save(
            $command->pageId === null ? null : Page::query()->lockForUpdate()->findOrFail($command->pageId),
            $command->attributes,
            $command->source,
            $command->author,
        ));
    }
}
