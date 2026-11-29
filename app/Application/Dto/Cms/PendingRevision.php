<?php

declare(strict_types=1);

namespace App\Application\Dto\Cms;

use Carbon\CarbonInterface;

/** A change of an existing page proposed by an assistant that waits for a person to accept or reject it; the live page is unchanged. */
final readonly class PendingRevision
{
    /**
     * @param  list<array<string, mixed>>  $blocks
     * @param  string|null  $author  "<user> via <assistant>"
     * @param  list<string>  $changes  labels of the fields that differ from the live page (Title, Slug, Description, Content)
     * @param  string  $contentHash  identifies this content; accepting it names the hash so that a later change of the proposal is not accepted unseen
     */
    public function __construct(
        public int $revisionId,
        public int $pageId,
        public string $pageTitle,
        public string $title,
        public string $slug,
        public ?string $description,
        public array $blocks,
        public ?string $author,
        public ?string $assistant,
        public array $changes,
        public ?CarbonInterface $proposedAt,
        public string $contentHash,
    ) {}
}
