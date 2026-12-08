<?php

declare(strict_types=1);

namespace App\Domain\Cms;

/** What builds a site when it is published (`CMS_BUILD_TRIGGER`, ADR-0010 Decision 4). */
enum BuildTriggerKind: string
{
    /** The site's publisher next to the CMS: seconds, and a publish may start while another one runs. */
    case Publisher = 'publisher';
    /** The site's Jenkins job: minutes, one publish of a site at a time. */
    case Jenkins = 'jenkins';

    /** The catalog key of how long a publish takes, for the texts of the admin. */
    public function durationTextKey(): string
    {
        return match ($this) {
            self::Publisher => 'admin.labels.buildDuration.publisher',
            self::Jenkins => 'admin.labels.buildDuration.jenkins',
        };
    }
}
