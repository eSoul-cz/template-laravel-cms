<?php

declare(strict_types=1);

namespace App\Domain\Cms;

/**
 * How the admin treats the sites (`CMS_SITE_MODE`). Settings are per site and shared blocks are shared in both modes; the
 * mode decides the pages and who edits them. With one site both modes look the same.
 */
enum SiteMode: string
{
    /** One admin for every site: a page appears on one or more sites, every editor edits all content. The default. */
    case Shared = 'shared';

    /** Each site is a tenant of the admin (`/admin/<site>/…`): a page belongs to exactly one site, members edit their sites. */
    case Scoped = 'scoped';
}
