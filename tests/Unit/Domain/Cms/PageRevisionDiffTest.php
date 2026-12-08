<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Cms;

use App\Domain\Cms\Diff\DiffLine;
use App\Domain\Cms\Diff\DiffOp;
use App\Domain\Cms\Diff\PageRevisionDiff;
use PHPUnit\Framework\TestCase;

final class PageRevisionDiffTest extends TestCase
{
    public function test_only_the_fields_that_differ_are_listed(): void
    {
        $live = ['title' => 'About', 'slug' => 'about', 'description' => null, 'blocks' => [['type' => 'text', 'data' => ['body' => 'Hello']]]];

        self::assertSame([], PageRevisionDiff::between($live, $live));

        $changes = PageRevisionDiff::between($live, ['title' => 'About us', 'description' => 'Who we are'] + $live);

        self::assertSame(['title', 'description'], array_map(static fn ($change): string => $change->field, $changes));
        self::assertSame(['admin.labels.diff.title', 'admin.labels.diff.description'], array_map(static fn ($change): string => $change->labelKey, $changes));
        self::assertSame([[DiffOp::Removed, 'About'], [DiffOp::Added, 'About us']], self::pairs($changes[0]->lines));
        self::assertSame([[DiffOp::Added, 'Who we are']], self::pairs($changes[1]->lines), 'null is no text');
    }

    public function test_blocks_are_compared_line_by_line(): void
    {
        $live = ['blocks' => [
            ['type' => 'heading', 'data' => ['level' => '2', 'text' => 'Title']],
            ['type' => 'text', 'data' => ['body' => "One.\n\nTwo."]],
        ]];
        $proposed = ['blocks' => [
            ['type' => 'heading', 'data' => ['level' => '2', 'text' => 'Title']],
            ['type' => 'text', 'data' => ['body' => "One.\n\nThree."]],
            ['type' => 'text', 'data' => ['body' => 'Four.', 'caption' => null]],
        ]];

        $changes = PageRevisionDiff::between($live, $proposed);

        self::assertCount(1, $changes);
        self::assertSame('admin.labels.diff.blocks', $changes[0]->labelKey);
        self::assertSame([
            [DiffOp::Same, '1. heading'],
            [DiffOp::Same, '    level: 2'],
            [DiffOp::Same, '    text: Title'],
            [DiffOp::Same, '2. text'],
            [DiffOp::Same, '    body: One.'],
            [DiffOp::Same, '          '],
            [DiffOp::Removed, '          Two.'],
            [DiffOp::Added, '          Three.'],
            [DiffOp::Added, '3. text'],
            [DiffOp::Added, '    body: Four.'],
        ], self::pairs($changes[0]->lines));
    }

    public function test_compare_handles_empty_sides(): void
    {
        self::assertSame([], PageRevisionDiff::compare([], []));
        self::assertSame([[DiffOp::Added, 'a']], self::pairs(PageRevisionDiff::compare([], ['a'])));
        self::assertSame([[DiffOp::Removed, 'a']], self::pairs(PageRevisionDiff::compare(['a'], [])));
    }

    public function test_a_long_text_is_diffed_without_a_table_and_keeps_its_common_ends(): void
    {
        // 10000 one-character lines is what a text block of 20000 characters can hold; the table would have 100 million cells.
        $before = array_fill(0, 10000, 'a');
        $after = $before;
        $before[5000] = 'old';
        $after[5000] = 'new';
        $after[5001] = 'also new';

        $start = microtime(true);
        $lines = PageRevisionDiff::compare($before, $after);

        self::assertLessThan(2.0, microtime(true) - $start);
        self::assertCount(10002, $lines);
        self::assertSame([DiffOp::Same, 'a'], [$lines[0]->op, $lines[0]->text]);
        self::assertSame(
            [[DiffOp::Removed, 'old'], [DiffOp::Removed, 'a'], [DiffOp::Added, 'new'], [DiffOp::Added, 'also new']],
            array_map(static fn (DiffLine $line): array => [$line->op, $line->text], array_slice($lines, 5000, 4)),
        );
        self::assertSame([DiffOp::Same, 'a'], [$lines[10001]->op, $lines[10001]->text]);
    }

    public function test_a_long_text_without_common_lines_is_all_removed_then_all_added(): void
    {
        $before = array_map(static fn (int $i): string => "old {$i}", range(1, 1000));
        $after = array_map(static fn (int $i): string => "new {$i}", range(1, 1000));

        $lines = PageRevisionDiff::compare($before, $after);

        self::assertCount(2000, $lines);
        self::assertSame(DiffOp::Removed, $lines[999]->op);
        self::assertSame(DiffOp::Added, $lines[1000]->op);
    }

    /**
     * @param  list<DiffLine>  $lines
     * @return list<array{0: DiffOp, 1: string}>
     */
    private static function pairs(array $lines): array
    {
        return array_map(static fn (DiffLine $line): array => [$line->op, $line->text], $lines);
    }
}
