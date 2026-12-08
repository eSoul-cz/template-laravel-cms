<?php

declare(strict_types=1);

namespace App\Domain\Cms;

enum PublishStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Success = 'success';
    case Failed = 'failed';
    /** A rollback whose answer was lost: whether the site switched is not known (ADR-0010 Decision 7). */
    case Unknown = 'unknown';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Queued, self::Running => 'info',
            self::Success => 'success',
            self::Failed => 'danger',
            self::Unknown => 'warning',
        };
    }

    public function isFinished(): bool
    {
        return $this !== self::Queued && $this !== self::Running;
    }
}
