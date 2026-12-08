<?php

declare(strict_types=1);

namespace App\Application\Contract\Cms;

use App\Domain\Cms\RollbackRefused;

/**
 * Switches a site back to a release it keeps (ADR-0010 Decision 7): the site's publisher (`POST /rollbacks`), which owns the
 * site's files. Only `CMS_BUILD_TRIGGER=publisher` can roll back; a Jenkins-built site is rolled back on the server.
 */
interface SiteRollback
{
    /**
     * @return array{previous: string, current: string} the release the site left and the one it serves now
     *
     * @throws RollbackRefused
     */
    public function rollBack(string $siteKey, string $release): array;

    /** The release the site serves (its `/.well-known/release`), or null when it cannot be read (a locked site, a network error). */
    public function servedRelease(string $siteUrl): ?string;
}
