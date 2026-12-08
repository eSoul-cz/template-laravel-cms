<?php

declare(strict_types=1);

namespace App\Domain\Cms\Blocks;

use App\Domain\Cms\Message;

/**
 * Checks the `blocks` of a page against the catalogue: a list of `{type, data}` items, a known type, only
 * the fields of that type, every field valid. Anything else is refused, never stored.
 */
final readonly class BlockValidator
{
    public function __construct(private BlockCatalogue $catalogue) {}

    /**
     * @return list<Message> the problems, each naming the block (1-based); empty when the blocks are valid
     */
    public function validate(mixed $blocks): array
    {
        if ($blocks === null) {
            return [];
        }

        if ( ! is_array($blocks)) {
            return [new Message('problems.blocks.notList')];
        }

        $problems = [];

        foreach (array_values($blocks) as $index => $block) {
            array_push($problems, ...$this->block($block, $index + 1));
        }

        return $problems;
    }

    /** @return list<Message> */
    private function block(mixed $block, int $number): array
    {
        $where = new Message('problems.where.block', ['index' => $number]);

        if ( ! is_array($block) || ! is_string($block['type'] ?? null) || ! is_array($block['data'] ?? null)) {
            return [new Message('problems.blocks.needsTypeAndData')->at($where)];
        }

        $extra = array_diff(array_keys($block), ['type', 'data']);

        if ($extra !== []) {
            return [new Message('problems.blocks.unknownKey', ['keys' => implode(', ', array_map(strval(...), $extra))])->at($where)];
        }

        $type = $this->catalogue->find($block['type']);

        if ($type === null) {
            return [new Message('problems.blocks.unknownType', ['type' => $block['type']])->at($where)];
        }

        $problems = [];
        $where = new Message('problems.where.blockOfType', ['index' => $number, 'type' => $type->name]);

        foreach (array_keys($block['data']) as $key) {
            if ($type->field((string) $key) === null) {
                $problems[] = new Message('problems.blocks.unknownField', ['field' => (string) $key])->at($where);
            }
        }

        foreach ($type->fields as $field) {
            $problem = $field->problem($block['data'][$field->name] ?? null);

            if ($problem !== null) {
                $problems[] = $problem->at($where);
            }
        }

        return $problems;
    }
}
