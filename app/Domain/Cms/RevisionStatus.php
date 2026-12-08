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

    /** The catalog key of the word the admin shows. */
    public function textKey(): string
    {
        return match ($this) {
            self::Applied => 'admin.labels.revisionStatus.applied',
            self::Pending => 'admin.labels.revisionStatus.pending',
            self::Rejected => 'admin.labels.revisionStatus.rejected',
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
