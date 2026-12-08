<?php

declare(strict_types=1);

namespace App\Domain\Cms\Blocks;

/** A block type of the component catalogue: a name the frontend renders and the fields of its data. */
final readonly class BlockType
{
    /**
     * @param  list<BlockField>  $fields
     * @param  string|null  $icon  name of a Heroicon case of the admin (for example `OutlinedH1`)
     * @param  string|null  $labelKey  catalog key of the name the admin shows; null falls back to the headline of the type's name
     */
    public function __construct(
        public string $name,
        public array $fields,
        public ?string $icon = null,
        public ?string $labelKey = null,
    ) {}

    public function field(string $name): ?BlockField
    {
        foreach ($this->fields as $field) {
            if ($field->name === $name) {
                return $field;
            }
        }

        return null;
    }

    /** @return array{type: string, fields: list<array<string, mixed>>} */
    public function describe(): array
    {
        return ['type' => $this->name, 'fields' => array_map(static fn (BlockField $field): array => $field->describe(), $this->fields)];
    }

    /**
     * JSON schema of one `{type, data}` block of this type.
     *
     * @return array<string, mixed>
     */
    public function jsonSchema(): array
    {
        $properties = [];

        foreach ($this->fields as $field) {
            $properties[$field->name] = $field->jsonSchema();
        }

        return [
            'type' => 'object',
            'properties' => [
                'type' => ['const' => $this->name],
                'data' => [
                    'type' => 'object',
                    'properties' => $properties,
                    'required' => array_values(array_map(static fn (BlockField $field): string => $field->name, array_filter($this->fields, static fn (BlockField $field): bool => $field->required))),
                    'additionalProperties' => false,
                ],
            ],
            'required' => ['type', 'data'],
            'additionalProperties' => false,
        ];
    }
}
