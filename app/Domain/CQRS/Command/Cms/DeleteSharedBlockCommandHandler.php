<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Domain\Cms\InvalidSharedBlock;
use App\Domain\Cms\Message;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\SharedBlock;
use App\Infrastructure\Models\SiteLocale;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;

#[HandlesCommand(DeleteSharedBlockCommand::class)]
final readonly class DeleteSharedBlockCommandHandler implements CommandHandlerInterface
{
    public function __construct(private ConnectionInterface $db) {}

    /** @throws InvalidSharedBlock */
    public function handle(CommandInterface $command): null
    {
        if ( ! $command instanceof DeleteSharedBlockCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        // The translation key never changes, so it is read before the transaction: the first read inside it is the lock of the
        // variants. Under REPEATABLE READ (MySQL, MariaDB) the first plain read fixes the snapshot, and a page saved while the
        // lock was waited for (its save holds a shared lock of the variants until it commits) would not be seen as using the
        // block. Run this handler outside of any other transaction for the same reason.
        $translationKey = SharedBlock::query()->findOrFail($command->sharedBlockId)->translation_key;

        $this->db->transaction(function () use ($command, $translationKey): void {
            // Every variant is locked, in the same order, before the remaining ones are read: deletes of two variants of one
            // block run one after the other, and the second sees the first one's deletion instead of counting it as remaining.
            $variants = SharedBlock::query()->where('translation_key', $translationKey)->orderBy('id')->lockForUpdate()->get();
            $block = $variants->firstWhere('id', $command->sharedBlockId) ?? throw new ModelNotFoundException()->setModel(SharedBlock::class, [$command->sharedBlockId]);
            $remaining = $variants->where('id', '!=', $block->id)->pluck('locale')->all();

            // A page keeps its content when a variant in its language, or in the default language of each of its sites, stays.
            $losing = $block->usingPages()->reject(static fn (Page $page): bool => in_array($page->locale, $remaining, true)
                || $page->siteIds() !== [] && SiteLocale::query()->whereIn('site_id', $page->siteIds())->where('position', 0)->whereNotIn('locale', $remaining)->doesntExist());

            if ($losing->isNotEmpty()) {
                throw new InvalidSharedBlock([new Message('problems.sharedBlock.inUse', [
                    'pages' => $losing->map(static fn (Page $page): string => "{$page->title} (/{$page->slug}, {$page->locale})")->implode(', '),
                ])]);
            }

            $block->delete();
        });

        return null;
    }
}
