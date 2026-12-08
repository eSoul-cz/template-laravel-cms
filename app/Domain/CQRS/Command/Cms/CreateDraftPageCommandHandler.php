<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Application\Dto\Cms\SavedPage;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\RevisionSource;
use App\Domain\CQRS\Cms\PageWriter;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Database\ConnectionInterface;
use LogicException;

#[HandlesCommand(CreateDraftPageCommand::class)]
final readonly class CreateDraftPageCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private PageWriter $writer,
    ) {}

    /** @throws InvalidPageContent */
    public function handle(CommandInterface $command): SavedPage
    {
        if ( ! $command instanceof CreateDraftPageCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        // The table defaults `is_published` to true, so the draft says false itself; nothing else is up to the caller. The
        // draft is never a site's home page and goes to the end of the site's order.
        $attributes = [
            'title' => $command->title,
            'slug' => $command->slug,
            'description' => $command->description,
            'blocks' => $command->blocks,
            'is_published' => false,
            'noindex' => false,
            ...($command->siteId === null ? [] : ['sites' => [['site_id' => $command->siteId, 'sort' => 0, 'in_menu' => true, 'is_home' => false]]]),
        ];

        return $this->db->transaction(fn (): SavedPage => $this->writer->save(null, $attributes, RevisionSource::Assistant, $command->author, $command->assistant));
    }
}
