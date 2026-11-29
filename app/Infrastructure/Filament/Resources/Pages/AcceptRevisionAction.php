<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Resources\Pages;

use App\Domain\CQRS\Cms\PageRevisions;
use App\Infrastructure\Models\PageRevision;
use Filament\Actions\Action;

/**
 * Accept for a row of a revision table. The click handler that is rendered with the row carries `contentHash`, the hash
 * of the content the person is shown, and the action receives it as its argument, so the acceptance applies that content
 * or none: a proposal that an assistant replaced in the meantime is refused, not accepted unseen.
 */
final class AcceptRevisionAction extends Action
{
    /** @return array<string, mixed>|null */
    public function getInvokedArguments(): ?array
    {
        $record = $this->getRecord();

        if (parent::getInvokedArguments() !== null || ! $record instanceof PageRevision) {
            return parent::getInvokedArguments();
        }

        return ['contentHash' => PageRevisions::contentHash($record)];
    }
}
