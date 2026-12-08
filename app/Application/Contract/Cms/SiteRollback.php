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

    /**
     * The release the site serves, from its publisher (`GET /release`, the project network): a site behind basic auth
     * answers the same. Null when it cannot be read (the publisher unreachable or answering otherwise) or there is none yet.
     */
    public function servedRelease(string $siteKey): ?string;
}
