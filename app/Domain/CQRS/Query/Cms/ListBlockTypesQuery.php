<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Cms;

use App\Domain\Cms\Blocks\BlockCatalogue;
use Esoul\Cqrs\Contracts\QueryInterface;

/**
 * The block catalogue: the block types a page may hold with their fields, which are required and their maximum lengths.
 * Use {@see BlockCatalogue::describe()} to list them and {@see BlockCatalogue::blocksJsonSchema()} for the input schema of
 * the blocks.
 *
 * @implements QueryInterface<BlockCatalogue>
 */
final readonly class ListBlockTypesQuery implements QueryInterface {}
