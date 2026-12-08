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

    /** The catalog key of the word the admin shows. */
    public function textKey(): string
    {
        return match ($this) {
            self::Queued => 'admin.labels.publishStatus.queued',
            self::Running => 'admin.labels.publishStatus.running',
            self::Success => 'admin.labels.publishStatus.success',
            self::Failed => 'admin.labels.publishStatus.failed',
            self::Unknown => 'admin.labels.publishStatus.unknown',
        };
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
