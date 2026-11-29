<?php

declare(strict_types=1);

namespace App\Domain\Cms\Diff;

/** What a line of a diff is: shared by both sides, only in the old text or only in the new one. */
enum DiffOp: string
{
    case Same = 'same';
    case Removed = 'removed';
    case Added = 'added';
}
