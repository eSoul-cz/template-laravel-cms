<?php

declare(strict_types=1);

namespace App\Application\Dto\Cms;

/**
 * What a write command did: the page it wrote, created or looked at, and the revision that recorded it. `revisionId` is null
 * when nothing changed (so nothing was recorded) and for a rejection; for an acceptance it is the revision that became the
 * history entry. `pending` is true when the change was stored only as a pending revision waiting for a person, and the page
 * itself is unchanged (a proposal or a restore by an assistant): `revisionId` is then the pending revision.
 */
final readonly class SavedPage
{
    public function __construct(public int $pageId, public ?int $revisionId, public bool $pending = false) {}
}
