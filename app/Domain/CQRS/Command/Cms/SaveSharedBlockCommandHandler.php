<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Domain\Cms\Blocks\BlockCatalogue;
use App\Domain\Cms\Blocks\BlockValidator;
use App\Domain\Cms\ContentLocale;
use App\Domain\Cms\InvalidSharedBlock;
use App\Domain\Cms\Message;
use App\Domain\Cms\PageLimits;
use App\Infrastructure\Models\SharedBlock;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use LogicException;

#[HandlesCommand(SaveSharedBlockCommand::class)]
final readonly class SaveSharedBlockCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private BlockCatalogue $catalogue,
    ) {}

    /** @throws InvalidSharedBlock */
    public function handle(CommandInterface $command): int
    {
        if ( ! $command instanceof SaveSharedBlockCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        return $this->db->transaction(function () use ($command): int {
            $block = $command->sharedBlockId === null
                ? $this->deletedVariant($command->attributes) ?? new SharedBlock()
                : SharedBlock::query()->lockForUpdate()->findOrFail($command->sharedBlockId);

            // A variant deleted before comes back with the new content, so the language is never blocked for the block.
            if ($block->trashed()) {
                $block->restore();
            }

            $attributes = $this->check($block, $command->attributes);
            $block->fill($attributes);

            if ($block->exists && ! $block->isDirty()) {
                return $block->id;
            }

            $block->save();
            $block->revisions()->create(['name' => $block->name, 'blocks' => $block->blocks, 'user_id' => $command->author?->id]);

            return $block->id;
        });
    }

    /** @param  array<string, mixed>  $attributes */
    private function deletedVariant(array $attributes): ?SharedBlock
    {
        $key = $attributes['translation_key'] ?? null;
        $locale = $attributes['locale'] ?? null;

        return is_string($key) && is_string($locale) ? SharedBlock::onlyTrashed()->variantOf($key, $locale)->lockForUpdate()->first() : null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed> the attributes to fill
     *
     * @throws InvalidSharedBlock
     */
    private function check(SharedBlock $block, array $attributes): array
    {
        $problems = [];
        $fill = [];

        if (array_key_exists('name', $attributes) || ! $block->exists) {
            $name = $attributes['name'] ?? null;

            if ( ! is_string($name) || trim($name) === '' || mb_strlen($name) > PageLimits::TITLE) {
                $problems[] = new Message('problems.sharedBlock.nameInvalid', ['max' => PageLimits::TITLE]);
            } else {
                $fill['name'] = $name;
            }
        }

        if ( ! $block->exists) {
            $locale = $attributes['locale'] ?? null;
            $key = $attributes['translation_key'] ?? null;

            if ( ! is_string($locale) || ! ContentLocale::isValid($locale)) {
                $problems[] = new Message('problems.language.invalid');
            } elseif ($key !== null && ( ! is_string($key) || ! Str::isUuid($key))) {
                $problems[] = new Message('problems.translationKey.invalid');
            } elseif (is_string($key) && SharedBlock::withTrashed()->variantOf($key, $locale)->exists()) {
                $problems[] = new Message('problems.sharedBlock.translationTaken', ['locale' => $locale]);
            } else {
                $fill['locale'] = $locale;
                $fill['translation_key'] = $key;
            }
        }

        if (array_key_exists('blocks', $attributes)) {
            // A shared block holds the blocks of a page, but never another shared block.
            $problems = [...$problems, ...new BlockValidator($this->catalogue->without(BlockCatalogue::SHARED))->validate($attributes['blocks'])];
            $fill['blocks'] = is_array($attributes['blocks']) ? array_values($attributes['blocks']) : null;
        }

        if ($problems !== []) {
            throw new InvalidSharedBlock($problems);
        }

        return $fill;
    }
}
