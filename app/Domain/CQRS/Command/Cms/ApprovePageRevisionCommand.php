<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Cms;

use App\Application\Dto\Cms\SavedPage;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\PageRevisionNotRestorable;
use App\Infrastructure\Models\User;
use Esoul\Cqrs\Contracts\CommandInterface;

/**
 * A person accepts the pending revision of an assistant: its title, slug, description and blocks are written to the page,
 * and the revision becomes an applied one in the history of the page, dated now (so it counts as a change since the last
 * publish) and still attributed to "<proposing user> via <assistant>", with `decider` recorded as who accepted it. The
 * published state, `noindex` and the social image of the page are not part of a proposal and stay as they are. Throws
 * {@see PageRevisionNotRestorable} when the revision is not pending, its page is deleted, another page has the slug now or the
 * proposal changed since the person saw it (`contentHash` is `PendingRevision::$contentHash` of what was shown; a later proposal
 * of an assistant replaces the pending revision in place), and {@see InvalidPageContent} when the content no longer matches the block catalogue.
 *
 * @implements CommandInterface<SavedPage>
 */
final readonly class ApprovePageRevisionCommand implements CommandInterface
{
    public function __construct(
        public int $revisionId,
        public User $decider,
        public string $contentHash,
    ) {}
}
