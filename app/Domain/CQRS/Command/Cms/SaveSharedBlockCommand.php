<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Domain\Cms\InvalidSharedBlock;
use App\Infrastructure\Models\User;
use Esoul\Cqrs\Contracts\CommandInterface;

/**
 * Creates (`sharedBlockId` null) or updates a shared block and records a revision of it. `attributes` may hold `name`,
 * `locale` (only for a new one), `translation_key` (only for a new one: a translation of an existing shared block) and
 * `blocks` (the block catalogue without `shared`); a missing key is left alone. Invalid content throws
 * {@see InvalidSharedBlock} and nothing is stored; a save that changes nothing records no revision. Returns the id.
 *
 * @implements CommandInterface<int>
 */
final readonly class SaveSharedBlockCommand implements CommandInterface
{
    /** @param  array<string, mixed>  $attributes */
    public function __construct(
        public ?int $sharedBlockId,
        public array $attributes,
        public ?User $author,
    ) {}
}
