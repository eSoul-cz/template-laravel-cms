<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Application\Dto\Cms\SavedPage;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\RevisionSource;
use App\Infrastructure\Models\User;
use Esoul\Cqrs\Contracts\CommandInterface;

/**
 * Creates (`pageId` null) or updates a page and records an applied revision of it: the way an admin form or the system
 * (a data migration) changes page content. Only the keys present in `attributes` are written (a key with null clears the
 * value, a missing key leaves it alone); content that is not valid (a text over its maximum length, a slug that another page
 * has, blocks that do not match the block catalogue) throws {@see InvalidPageContent} and nothing is stored. A save that
 * changes nothing records no revision (`SavedPage::$revisionId` is null).
 *
 * An assistant never saves a page: it creates a draft page ({@see CreateDraftPageCommand}) or proposes a revision
 * ({@see ProposePageRevisionCommand}); `source` Assistant here is a programming error and throws a LogicException.
 *
 * @implements CommandInterface<SavedPage>
 */
final readonly class SavePageCommand implements CommandInterface
{
    /** @param  array<string, mixed>  $attributes  fillable attributes of the page */
    public function __construct(
        public ?int $pageId,
        public array $attributes,
        public RevisionSource $source,
        public ?User $author,
    ) {}
}
