<?php

declare(strict_types=1);

namespace App\Domain\Cms\Diff;

/** One line of a diff. */
final readonly class DiffLine
{
    public function __construct(public DiffOp $op, public string $text) {}
}
