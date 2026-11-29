<?php

declare(strict_types=1);

namespace App\Domain\Cms;

/** Maximum lengths of the text fields of a page; the admin form, the commands and the block catalogue's JSON schema share them. */
final class PageLimits
{
    public const int TITLE = 255;

    public const int SLUG = 100;

    public const int DESCRIPTION = 300;

    /** Path of an image on the cms-media disk. */
    public const int PATH = 255;
}
