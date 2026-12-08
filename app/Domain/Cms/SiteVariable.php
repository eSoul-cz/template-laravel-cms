<?php

declare(strict_types=1);

namespace App\Domain\Cms;

/**
 * The per-site environment variables `CMS_SITE_<KEY>_<variable>`, where `<KEY>` is the site key in upper case with `-`
 * replaced by `_`. They are secrets of the stack, never stored in the database.
 */
enum SiteVariable: string
{
    /** Bearer token of GET /cms-api/v1/export, read by the site's publisher (or build); it chooses the site. */
    case ExportToken = 'EXPORT_TOKEN';

    /** Bearer token with which the publisher (or Jenkins) reports the result of a publish of this site. */
    case CallbackToken = 'CALLBACK_TOKEN';

    /** Bearer token of the CMS's calls to the site's publisher. */
    case PublisherToken = 'PUBLISHER_TOKEN';

    /** The site's Jenkins job, only with CMS_BUILD_TRIGGER=jenkins. */
    case JenkinsJobUrl = 'JENKINS_JOB_URL';

    /** `<KEY>` of a site key: upper case, `-` replaced by `_`. */
    public static function envKey(string $siteKey): string
    {
        return strtoupper(str_replace('-', '_', $siteKey));
    }

    /** `CMS_SITE_<KEY>_<variable>` of a site key. */
    public function envName(string $siteKey): string
    {
        return 'CMS_SITE_' . self::envKey($siteKey) . '_' . $this->value;
    }
}
