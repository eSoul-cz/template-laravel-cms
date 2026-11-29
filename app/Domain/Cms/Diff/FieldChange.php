<?php

declare(strict_types=1);

namespace App\Domain\Cms\Diff;

/** What a proposal changes in one field of a page: the lines of the diff between the live value and the proposed one. */
final readonly class FieldChange
{
    /** @param  list<DiffLine>  $lines */
    public function __construct(
        public string $field,
        public string $label,
        public array $lines,
    ) {}
}
