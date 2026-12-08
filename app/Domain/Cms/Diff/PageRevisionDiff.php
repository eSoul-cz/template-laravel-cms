<?php

declare(strict_types=1);

namespace App\Domain\Cms\Diff;

/** The difference between the live content of a page and a proposal, field by field, as lines a person can read in the admin. */
final class PageRevisionDiff
{
    /** The fields a proposal may change and the catalog keys of their labels. */
    public const array FIELDS = [
        'title' => 'admin.labels.diff.title',
        'slug' => 'admin.labels.diff.slug',
        'description' => 'admin.labels.diff.description',
        'blocks' => 'admin.labels.diff.blocks',
    ];

    /** Most cells of the table the line diff may build (about 10 MB); above it the diff is coarser, see {@see self::compare()}. */
    public const int MAX_CELLS = 250_000;

    /**
     * @param  array<string, mixed>  $live  `title`, `slug`, `description`, `blocks` of the page
     * @param  array<string, mixed>  $proposed  the same keys of the proposal
     * @return list<FieldChange> only the fields that differ
     */
    public static function between(array $live, array $proposed): array
    {
        $changes = [];

        foreach (self::FIELDS as $field => $labelKey) {
            $before = self::lines($field, $live[$field] ?? null);
            $after = self::lines($field, $proposed[$field] ?? null);

            if ($before !== $after) {
                $changes[] = new FieldChange($field, $labelKey, self::compare($before, $after));
            }
        }

        return $changes;
    }

    /**
     * The line diff of two texts (longest common subsequence, so a moved block shows as removed and added). The work is
     * bounded for any input: when the table would exceed {@see self::MAX_CELLS} the common first and last lines are kept
     * as they are and what lies between them is shown as all removed, then all added, without a table.
     *
     * @param  list<string>  $before
     * @param  list<string>  $after
     * @return list<DiffLine>
     */
    public static function compare(array $before, array $after): array
    {
        if ((count($before) + 1) * (count($after) + 1) > self::MAX_CELLS) {
            return self::coarse($before, $after);
        }

        $rows = count($before);
        $columns = count($after);
        // $common[$i][$j]: length of the longest common subsequence of the tails from $i and $j.
        $common = array_fill(0, $rows + 1, array_fill(0, $columns + 1, 0));

        for ($i = $rows - 1; $i >= 0; $i--) {
            for ($j = $columns - 1; $j >= 0; $j--) {
                $common[$i][$j] = $before[$i] === $after[$j]
                    ? $common[$i + 1][$j + 1] + 1
                    : max($common[$i + 1][$j], $common[$i][$j + 1]);
            }
        }

        $lines = [];
        $i = 0;
        $j = 0;

        while ($i < $rows && $j < $columns) {
            if ($before[$i] === $after[$j]) {
                $lines[] = new DiffLine(DiffOp::Same, $before[$i]);
                $i++;
                $j++;
            } elseif ($common[$i + 1][$j] >= $common[$i][$j + 1]) {
                $lines[] = new DiffLine(DiffOp::Removed, $before[$i++]);
            } else {
                $lines[] = new DiffLine(DiffOp::Added, $after[$j++]);
            }
        }

        for (; $i < $rows; $i++) {
            $lines[] = new DiffLine(DiffOp::Removed, $before[$i]);
        }

        for (; $j < $columns; $j++) {
            $lines[] = new DiffLine(DiffOp::Added, $after[$j]);
        }

        return $lines;
    }

    /**
     * The diff without a table: the lines both texts start and end with are the same, the rest is removed and added.
     *
     * @param  list<string>  $before
     * @param  list<string>  $after
     * @return list<DiffLine>
     */
    private static function coarse(array $before, array $after): array
    {
        $start = 0;
        $limit = min(count($before), count($after));

        while ($start < $limit && $before[$start] === $after[$start]) {
            $start++;
        }

        $endBefore = count($before);
        $endAfter = count($after);

        while ($endBefore > $start && $endAfter > $start && $before[$endBefore - 1] === $after[$endAfter - 1]) {
            $endBefore--;
            $endAfter--;
        }

        $lines = [];

        foreach (array_slice($before, 0, $start) as $line) {
            $lines[] = new DiffLine(DiffOp::Same, $line);
        }

        foreach (array_slice($before, $start, $endBefore - $start) as $line) {
            $lines[] = new DiffLine(DiffOp::Removed, $line);
        }

        foreach (array_slice($after, $start, $endAfter - $start) as $line) {
            $lines[] = new DiffLine(DiffOp::Added, $line);
        }

        foreach (array_slice($before, $endBefore) as $line) {
            $lines[] = new DiffLine(DiffOp::Same, $line);
        }

        return $lines;
    }

    /** @return list<string> */
    private static function lines(string $field, mixed $value): array
    {
        if ($field === 'blocks') {
            return self::blockLines($value);
        }

        return $value === null || $value === '' ? [] : self::split(is_scalar($value) ? (string) $value : '');
    }

    /**
     * One header line per block (`1. heading`) and a line per field, a multi-line value on several lines.
     *
     * @return list<string>
     */
    private static function blockLines(mixed $blocks): array
    {
        if ( ! is_array($blocks)) {
            return [];
        }

        $lines = [];

        foreach (array_values($blocks) as $index => $block) {
            $type = is_array($block) && is_string($block['type'] ?? null) ? $block['type'] : '?';
            $lines[] = ($index + 1) . '. ' . $type;

            foreach (is_array($block) && is_array($block['data'] ?? null) ? $block['data'] : [] as $name => $value) {
                if ($value === null || $value === '') {
                    continue;
                }

                foreach (self::split(is_scalar($value) ? (string) $value : (string) json_encode($value)) as $position => $line) {
                    $lines[] = '    ' . ($position === 0 ? "{$name}: " : str_repeat(' ', strlen("{$name}: "))) . $line;
                }
            }
        }

        return $lines;
    }

    /** @return list<string> */
    private static function split(string $text): array
    {
        return explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
    }
}
