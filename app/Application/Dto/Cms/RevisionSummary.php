<?php

declare(strict_types=1);

namespace App\Application\Dto\Cms;

use App\Domain\Cms\RevisionSource;
use App\Domain\Cms\RevisionStatus;
use Carbon\CarbonInterface;

/** One revision of a page: who wrote it, through what, what became of it and when. */
final readonly class RevisionSummary
{
    /**
     * @param  string|null  $author  "<user>", or "<user> via <assistant>" for an assistant; null for the system
     * @param  string|null  $decidedBy  the person who accepted or rejected a proposal
     */
    public function __construct(
        public int $id,
        public int $pageId,
        public RevisionSource $source,
        public RevisionStatus $status,
        public ?string $author,
        public ?string $assistant,
        public ?string $decidedBy,
        public ?CarbonInterface $createdAt,
        public string $title,
        public string $slug,
        public bool $isPublished,
        public bool $noindex,
        public int $blockCount,
    ) {}
}
