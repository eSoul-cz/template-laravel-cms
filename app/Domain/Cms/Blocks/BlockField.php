<?php

declare(strict_types=1);

namespace App\Domain\Cms\Blocks;

use App\Domain\Cms\Message;

/** One field of a block type: the admin form is built from it, the validator checks the stored data against it and the JSON schema of the tools describes it. */
final readonly class BlockField
{
    /** A character that trim() keeps: a text with at least one of them is not blank. */
    public const string NOT_BLANK_PATTERN = '[^ \t\n\r\x00\x0B]';

    /** What an image field holds: a file directly in `images/` of the media disk, never a path that leaves it. */
    public const string IMAGE_PATH_PATTERN = '^images/[A-Za-z0-9][A-Za-z0-9._-]{0,200}$';

    /** What a shared block field holds: the translation key of a shared block. */
    public const string UUID_PATTERN = '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$';

    /**
     * @param  array<array-key, string>  $options  `Choice` only: allowed stored value => catalog key of its label
     * @param  string|null  $default  value a new block starts with
     * @param  string|null  $hint  what the field holds, in English: the description of the field for the tools of a connector
     * @param  string|null  $labelKey  catalog key of the label of the admin form; null falls back to the headline of the name
     * @param  string|null  $hintKey  catalog key of the help text of the admin form
     */
    public function __construct(
        public string $name,
        public BlockFieldType $type,
        public bool $required = false,
        public ?int $maxLength = null,
        public array $options = [],
        public ?string $default = null,
        public ?string $hint = null,
        public ?string $labelKey = null,
        public ?string $hintKey = null,
    ) {}

    /** The problem with `$value` (the field is present in the data), or null when it is valid. */
    public function problem(mixed $value): ?Message
    {
        if ($this->type === BlockFieldType::Choice) {
            return $this->choiceProblem($value);
        }

        if ($value === null) {
            return $this->required ? new Message('problems.blocks.fieldRequired', ['field' => $this->name]) : null;
        }

        if ( ! is_string($value)) {
            return new Message('problems.blocks.fieldMustBeString', ['field' => $this->name]);
        }

        if ($this->required && trim($value) === '') {
            return new Message('problems.blocks.fieldRequired', ['field' => $this->name]);
        }

        if ($this->maxLength !== null && mb_strlen($value) > $this->maxLength) {
            return new Message('problems.blocks.fieldTooLong', ['field' => $this->name, 'max' => $this->maxLength]);
        }

        if ($this->type === BlockFieldType::Image && $value !== '' && preg_match('#' . self::IMAGE_PATH_PATTERN . '#', $value) !== 1) {
            return new Message('problems.blocks.fieldImagePath', ['field' => $this->name]);
        }

        if ($this->type === BlockFieldType::SharedBlock && $value !== '' && preg_match('#' . self::UUID_PATTERN . '#', $value) !== 1) {
            return new Message('problems.blocks.fieldSharedKey', ['field' => $this->name]);
        }

        return null;
    }

    /**
     * The field as the tools describe it to an assistant: name, kind, required, maximum length, allowed values, default and hint.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return array_filter([
            'name' => $this->name,
            'type' => $this->type->value,
            'required' => $this->required,
            'maxLength' => $this->maxLength,
            'allowedValues' => $this->options === [] ? null : array_map(strval(...), array_keys($this->options)),
            'default' => $this->default,
            'hint' => $this->hint,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * JSON schema of the value, equivalent to {@see self::problem()}: an optional field may also be null.
     *
     * @return array<string, mixed>
     */
    public function jsonSchema(): array
    {
        $schema = match ($this->type) {
            BlockFieldType::Choice => ['enum' => $this->choiceValues()],
            BlockFieldType::Image => ['type' => 'string', 'pattern' => self::IMAGE_PATH_PATTERN],
            BlockFieldType::SharedBlock => ['type' => 'string', 'pattern' => self::UUID_PATTERN],
            BlockFieldType::Text, BlockFieldType::Textarea => ['type' => 'string'],
        };

        if ($this->maxLength !== null) {
            $schema['maxLength'] = $this->maxLength;
        }

        // problem() refuses a required text that is only whitespace as trim() sees it, so the schema does too (a bare minLength would let it through).
        if ($this->required && in_array($this->type, [BlockFieldType::Text, BlockFieldType::Textarea], true)) {
            $schema['pattern'] = self::NOT_BLANK_PATTERN;
        }

        if ($this->default !== null) {
            $schema['default'] = $this->default;
        }

        if ($this->hint !== null) {
            $schema['description'] = $this->hint;
        }

        if ( ! $this->required) {
            $schema = ['anyOf' => [$schema, ['type' => 'null']]] + ($this->hint === null ? [] : ['description' => $this->hint]);
        }

        return $schema;
    }

    /**
     * The values choiceProblem() accepts: the stored strings and, for an option written as an integer ("2"), the integer too.
     *
     * @return list<string|int>
     */
    private function choiceValues(): array
    {
        $values = [];

        foreach (array_keys($this->options) as $option) {
            $values[] = (string) $option;

            if (is_int($option) || (string) (int) $option === (string) $option) {
                $values[] = (int) $option;
            }
        }

        return $values;
    }

    private function choiceProblem(mixed $value): ?Message
    {
        if ($value === null || $value === '') {
            return $this->required ? new Message('problems.blocks.fieldRequired', ['field' => $this->name]) : null;
        }

        if ( ! is_string($value) && ! is_int($value)) {
            return $this->choiceRefused();
        }

        foreach (array_keys($this->options) as $option) {
            if ((string) $option === (string) $value) {
                return null;
            }
        }

        return $this->choiceRefused();
    }

    private function choiceRefused(): Message
    {
        return new Message('problems.blocks.fieldChoice', ['field' => $this->name, 'options' => implode(', ', array_map(strval(...), array_keys($this->options)))]);
    }
}
