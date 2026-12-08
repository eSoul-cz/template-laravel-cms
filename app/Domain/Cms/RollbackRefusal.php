<?php

declare(strict_types=1);

namespace App\Domain\Cms;

/** Why a site could not be rolled back ({@see RollbackRefused}). */
enum RollbackRefusal: string
{
    /** A build runs or a publish waits to be built: it would replace the rollback at once (the publisher's 409). */
    case Busy = 'busy';
    /** The site does not have the release (the publisher keeps the last three; its 422). */
    case UnknownRelease = 'unknown_release';
    /** The site's builds do not go through a publisher, or its token is not set. */
    case Unsupported = 'unsupported';
    /** The publisher could not be reached or could not switch the release. */
    case Failed = 'failed';
    /** The answer was lost and the publisher cannot say which release the site serves: automatic publishing pauses. */
    case Unknown = 'unknown';
}
