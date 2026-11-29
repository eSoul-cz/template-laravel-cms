<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Application\Dto\Cms\SavedPage;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\PageRevisionNotRestorable;
use App\Domain\Cms\RevisionSource;
use App\Infrastructure\Models\User;
use Esoul\Cqrs\Contracts\CommandInterface;

/**
 * Writes the content of an earlier revision back to its page. The history is never rewritten: the restore is a new
 * revision, and it brings a deleted page back. The source decides what a restore may do:
 *
 * - Admin and System write the page (the whole snapshot, the published state included) at once, like any other save.
 * - Assistant only proposes: the title, slug, description and blocks of the revision become the pending revision of the page
 *   ({@see ProposePageRevisionCommand}, `SavedPage::$pending` is true), never a write to `pages`; a deleted page is not
 *   brought back by an assistant.
 *
 * A revision that still waits for approval is not restorable (accept or reject it). Throws
 * {@see PageRevisionNotRestorable} for that, when another page took the slug since, and, for an assistant, when the page is
 * deleted; {@see InvalidPageContent} when the blocks no longer match the block catalogue or an assistant would move the
 * slug of a published page.
 *
 * @implements CommandInterface<SavedPage>
 */
final readonly class RestorePageRevisionCommand implements CommandInterface
{
    /** @param  string|null  $assistant  name of the assistant when `source` is Assistant */
    public function __construct(
        public int $revisionId,
        public RevisionSource $source,
        public ?User $author,
        public ?string $assistant = null,
    ) {}
}
