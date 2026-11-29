<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Cms;

use App\Domain\Cms\Blocks\BlockCatalogue;
use Esoul\Cqrs\Attributes\HandlesQuery;
use Esoul\Cqrs\Contracts\QueryHandlerInterface;
use Esoul\Cqrs\Contracts\QueryInterface;
use LogicException;

#[HandlesQuery(ListBlockTypesQuery::class)]
final readonly class ListBlockTypesQueryHandler implements QueryHandlerInterface
{
    public function __construct(private BlockCatalogue $catalogue) {}

    public function handle(QueryInterface $query): BlockCatalogue
    {
        if ( ! $query instanceof ListBlockTypesQuery) {
            throw new LogicException('Unsupported query: ' . $query::class);
        }

        return $this->catalogue;
    }
}
