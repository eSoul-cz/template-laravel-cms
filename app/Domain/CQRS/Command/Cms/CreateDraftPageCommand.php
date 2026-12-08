<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Application\Dto\Cms\SavedPage;
use App\Domain\Cms\InvalidPageContent;
use App\Infrastructure\Models\User;
use Esoul\Cqrs\Contracts\CommandInterface;

/**
 * An assistant creates a new page for `author`. The page is a draft: the command sets `is_published` to false itself,
 * and the page is never a site's home page, never `noindex`, and has `sort` 0 on its site; the caller cannot set any of them.
 * It goes on the site `siteId`, or, without one, on the only site when there is exactly one (no site otherwise; in the
 * `scoped` site mode a page needs its site). A person publishes it in the admin. The first revision of the page has the
 * source Assistant, the author and the assistant's name (shown as "<author> via <assistant>"). Throws
 * {@see InvalidPageContent} (a text over its maximum length, a slug that is malformed or that a page of the same site, a
 * deleted one included, has, blocks that do not match the block catalogue, a site that does not exist); nothing is stored then.
 *
 * @implements CommandInterface<SavedPage>
 */
final readonly class CreateDraftPageCommand implements CommandInterface
{
    /**
     * @param  list<array<string, mixed>>  $blocks  `{type, data}` items of the block catalogue
     * @param  string|null  $assistant  name of the assistant (Claude, ChatGPT) the author connected
     */
    public function __construct(
        public string $title,
        public string $slug,
        public ?string $description,
        public array $blocks,
        public User $author,
        public ?string $assistant = null,
        public ?int $siteId = null,
    ) {}
}
