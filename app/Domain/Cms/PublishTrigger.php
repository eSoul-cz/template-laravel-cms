<?php

declare(strict_types=1);

namespace App\Domain\Cms;

/** What started a publish; the publisher receives it with the publish and the history shows it. */
enum PublishTrigger: string
{
    /** A content change, with `DEPLOY_SCHEME=auto`. */
    case Auto = 'auto';
    /** The Publish button, or Rebuild now. */
    case Manual = 'manual';
    /** The build a publisher runs when it starts (a code deploy), reported to `POST /cms-api/v1/publishes`. */
    case Start = 'start';
    /** An administrator switched the site back to an earlier release (ADR-0010 Decision 7): no build, a row of the history. */
    case Rollback = 'rollback';

    public function color(): string
    {
        return match ($this) {
            self::Auto => 'info',
            self::Manual => 'gray',
            self::Start => 'warning',
            self::Rollback => 'danger',
        };
    }
}
