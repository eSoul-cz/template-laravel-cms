<?php

declare(strict_types=1);

namespace App\Domain\Cms;

/**
 * What became of the content of a revision: `Applied` is content a page had (the history), `Pending` is a proposal of
 * an assistant for an existing page that waits for a person to accept it in the admin (it never reached the page and
 * the export never reads it), `Rejected` is a proposal a person turned down.
 */
enum RevisionStatus: string
{
    case Applied = 'applied';
    case Pending = 'pending';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Applied => 'Applied',
            self::Pending => 'Waiting for approval',
            self::Rejected => 'Rejected',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Applied => 'gray',
            self::Pending => 'warning',
            self::Rejected => 'danger',
        };
    }
}
