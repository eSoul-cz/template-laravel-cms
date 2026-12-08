<?php

declare(strict_types=1);

namespace App\Domain\Cms;

/**
 * Who wrote a page revision: a person in the admin, an assistant acting for a user (a tool of a connector that the
 * user authorised) or the system (a data migration, a seed).
 */
enum RevisionSource: string
{
    case Admin = 'admin';
    case Assistant = 'assistant';
    case System = 'system';

    /** The catalog key of the word the admin shows. */
    public function textKey(): string
    {
        return match ($this) {
            self::Admin => 'admin.labels.revisionSource.admin',
            self::Assistant => 'admin.labels.revisionSource.assistant',
            self::System => 'admin.labels.revisionSource.system',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Admin => 'gray',
            self::Assistant => 'warning',
            self::System => 'info',
        };
    }
}
