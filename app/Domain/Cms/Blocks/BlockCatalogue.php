<?php

declare(strict_types=1);

namespace App\Domain\Cms\Blocks;

use App\Domain\Cms\PageLimits;

/**
 * The one description of the block types a page may hold, with the fields, which are required and their maximum
 * lengths. The Filament Builder of the page form is built from it, {@see BlockValidator} checks every write and the
 * export against it, and the tools of a connector take their input schema ({@see self::blocksJsonSchema()}) and their
 * description of the types ({@see self::describe()}) from it, so none of them can drift apart. A project adds a
 * component of its own in {@see self::standard()}: the block type with its fields, each text field with a maximum
 * length. The exporter and the frontend of the content contract must render the new type too.
 */
final readonly class BlockCatalogue
{
    /** Longest body of a text block; a longer text is split over several blocks. */
    public const int BODY_MAX_LENGTH = 20000;

    /** @param  list<BlockType>  $types */
    public function __construct(public array $types) {}

    public static function standard(): self
    {
        return new self([
            new BlockType('heading', [
                new BlockField('level', BlockFieldType::Choice, required: true, options: ['2' => 'Heading 2', '3' => 'Heading 3'], default: '2'),
                new BlockField('text', BlockFieldType::Text, required: true, maxLength: 255),
            ], icon: 'OutlinedH1'),
            new BlockType('text', [
                new BlockField('body', BlockFieldType::Textarea, required: true, maxLength: self::BODY_MAX_LENGTH, hint: 'Plain text. A blank line starts a new paragraph.'),
            ], icon: 'OutlinedBars3BottomLeft'),
            new BlockType('image', [
                new BlockField('image', BlockFieldType::Image, required: true, maxLength: PageLimits::PATH),
                new BlockField('alt', BlockFieldType::Text, required: true, maxLength: 255, hint: 'Describe the image for screen readers.'),
                new BlockField('caption', BlockFieldType::Text, maxLength: 255),
            ], icon: 'OutlinedPhoto'),
        ]);
    }

    public function find(string $name): ?BlockType
    {
        foreach ($this->types as $type) {
            if ($type->name === $name) {
                return $type;
            }
        }

        return null;
    }

    /**
     * The types with their fields, in the shape a tool lists them to an assistant.
     *
     * @return list<array{type: string, fields: list<array<string, mixed>>}>
     */
    public function describe(): array
    {
        return array_map(static fn (BlockType $type): array => $type->describe(), $this->types);
    }

    /**
     * JSON schema of the `blocks` of a page: a list of `{type, data}` where the data of each type has exactly the fields
     * of the type.
     *
     * @return array<string, mixed>
     */
    public function blocksJsonSchema(): array
    {
        return [
            'type' => 'array',
            'items' => ['oneOf' => array_map(static fn (BlockType $type): array => $type->jsonSchema(), $this->types)],
        ];
    }
}
