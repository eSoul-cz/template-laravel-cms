<?php

declare(strict_types=1);

namespace App\Domain\Cms;

/** How content reaches the sites (`DEPLOY_SCHEME`, ADR-0010 Decision 9). */
enum DeployScheme: string
{
    /** Every accepted content change publishes the sites it affects; needs the publisher. */
    case Auto = 'auto';
    /** An editor publishes with the Publish button. */
    case Manual = 'manual';
}
