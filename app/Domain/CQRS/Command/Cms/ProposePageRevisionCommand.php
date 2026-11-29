<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Application\Dto\Cms\SavedPage;
use App\Domain\Cms\InvalidPageContent;
use App\Infrastructure\Models\User;
use Esoul\Cqrs\Contracts\CommandInterface;

/**
 * An assistant proposes a change to an existing page for `author`. The change is a pending revision in its own table:
 * it is never written to `pages` and the export never reads it, whether the page is published or not; a person accepts
 * it ({@see ApprovePageRevisionCommand}) or rejects it ({@see RejectPageRevisionCommand}) in the admin. A page has at most
 * one pending revision: a later proposal continues from it (keys that are not sent keep the pending value, or the live one
 * when nothing is pending). A proposal equal to the live page is no change: nothing is recorded and a pending revision
 * that it makes pointless is rejected.
 *
 * `changes` may hold only `title`, `slug`, `description` and `blocks`; any other key (`is_published`, `is_home`, `sort`,
 * `noindex`, `og_image`) is refused, and so is a different `slug` for a published page or the home page. All of that
 * throws {@see InvalidPageContent}, as do the maximum lengths, a slug another page has and blocks that do not match the block
 * catalogue. A page that does not exist or is deleted throws a ModelNotFoundException.
 *
 * @implements CommandInterface<SavedPage>
 */
final readonly class ProposePageRevisionCommand implements CommandInterface
{
    /**
     * @param  array<string, mixed>  $changes
     * @param  string|null  $assistant  name of the assistant (Claude, ChatGPT) the author connected
     */
    public function __construct(
        public int $pageId,
        public array $changes,
        public User $author,
        public ?string $assistant = null,
    ) {}
}
