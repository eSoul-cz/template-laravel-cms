<?php

declare(strict_types=1);

namespace App\Domain\Cms;

/** Whether the notification e-mail of a stored form submission left the application. */
enum FormMailStatus: string
{
    case Pending = 'pending';
    case Sent = 'sent';
    case Failed = 'failed';

    /** The catalog key of the word the admin shows. */
    public function textKey(): string
    {
        return match ($this) {
            self::Pending => 'admin.labels.formMailStatus.pending',
            self::Sent => 'admin.labels.formMailStatus.sent',
            self::Failed => 'admin.labels.formMailStatus.failed',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Sent => 'success',
            self::Failed => 'danger',
        };
    }
}
