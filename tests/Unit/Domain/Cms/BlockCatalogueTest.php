<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Cms;

use App\Domain\Cms\Blocks\BlockCatalogue;
use App\Domain\Cms\Blocks\BlockField;
use App\Domain\Cms\Blocks\BlockFieldType;
use App\Domain\Cms\Blocks\BlockType;
use App\Domain\Cms\Blocks\BlockValidator;
use PHPUnit\Framework\TestCase;
use Tests\Support\Problems;

final class BlockCatalogueTest extends TestCase
{
    public function test_every_text_field_of_the_standard_catalogue_has_a_maximum_length(): void
    {
        foreach (BlockCatalogue::standard()->types as $type) {
            foreach ($type->fields as $field) {
                if (in_array($field->type, [BlockFieldType::Text, BlockFieldType::Textarea, BlockFieldType::Image], true)) {
                    self::assertNotNull($field->maxLength, "{$type->name}.{$field->name} has no maximum length");
                }
            }
        }
    }

    public function test_describe_lists_the_types_with_required_maximum_lengths_allowed_values_and_hints(): void
    {
        self::assertSame([
            ['type' => 'heading', 'fields' => [
                ['name' => 'level', 'type' => 'choice', 'required' => true, 'allowedValues' => ['2', '3'], 'default' => '2'],
                ['name' => 'text', 'type' => 'text', 'required' => true, 'maxLength' => 255],
            ]],
            ['type' => 'text', 'fields' => [
                ['name' => 'body', 'type' => 'textarea', 'required' => true, 'maxLength' => 20000, 'hint' => 'Plain text. A blank line starts a new paragraph.'],
            ]],
            ['type' => 'image', 'fields' => [
                ['name' => 'image', 'type' => 'image', 'required' => true, 'maxLength' => 255],
                ['name' => 'alt', 'type' => 'text', 'required' => true, 'maxLength' => 255, 'hint' => 'Describe the image for screen readers.'],
                ['name' => 'caption', 'type' => 'text', 'required' => false, 'maxLength' => 255],
            ]],
            ['type' => 'shared', 'fields' => [
                ['name' => 'shared_block', 'type' => 'shared_block', 'required' => true, 'hint' => 'The shared block whose content appears here, in the page\'s language.'],
            ]],
        ], BlockCatalogue::standard()->describe());
    }

    public function test_the_json_schema_of_the_blocks_is_generated_from_the_types(): void
    {
        $schema = BlockCatalogue::standard()->blocksJsonSchema();

        self::assertSame('array', $schema['type']);
        self::assertCount(4, $schema['items']['oneOf']);

        $heading = $schema['items']['oneOf'][0];
        self::assertSame(['const' => 'heading'], $heading['properties']['type']);
        self::assertSame(['type', 'data'], $heading['required']);
        self::assertFalse($heading['additionalProperties']);
        self::assertFalse($heading['properties']['data']['additionalProperties']);
        self::assertSame(['level', 'text'], $heading['properties']['data']['required']);
        self::assertSame(['enum' => ['2', 2, '3', 3], 'default' => '2'], $heading['properties']['data']['properties']['level'], 'the validator accepts 2 as well as "2"');
        self::assertSame(['type' => 'string', 'maxLength' => 255, 'pattern' => BlockField::NOT_BLANK_PATTERN], $heading['properties']['data']['properties']['text']);

        $image = $schema['items']['oneOf'][2]['properties']['data'];
        self::assertSame(['image', 'alt'], $image['required']);
        self::assertSame(BlockField::IMAGE_PATH_PATTERN, $image['properties']['image']['pattern']);
        self::assertSame(
            ['anyOf' => [['type' => 'string', 'maxLength' => 255], ['type' => 'null']]],
            $image['properties']['caption'],
            'an optional field may be null',
        );
    }

    public function test_the_schema_and_the_validator_accept_the_same_choices_and_texts(): void
    {
        $catalogue = BlockCatalogue::standard();
        $validator = new BlockValidator($catalogue);
        $schema = $catalogue->blocksJsonSchema()['items']['oneOf'];

        // Choice: every value the schema enumerates is valid, and a value it does not list is not.
        foreach ($schema[0]['properties']['data']['properties']['level']['enum'] as $level) {
            self::assertSame([], $validator->validate([['type' => 'heading', 'data' => ['level' => $level, 'text' => 'Title']]]), 'level ' . var_export($level, true));
        }
        self::assertNotSame([], $validator->validate([['type' => 'heading', 'data' => ['level' => 4, 'text' => 'Title']]]));

        // Blank text: the validator refuses what the pattern does not match, the same set of characters trim() strips.
        $pattern = '#' . BlockField::NOT_BLANK_PATTERN . '#';
        foreach ([' ', "\n\t ", "\0", "\x0B", "\r\n"] as $blank) {
            self::assertSame(0, preg_match($pattern, $blank));
            self::assertNotSame([], $validator->validate([['type' => 'text', 'data' => ['body' => $blank]]]));
        }
        foreach (['a', ' a ', "\n.\n"] as $text) {
            self::assertSame(1, preg_match($pattern, $text));
            self::assertSame([], $validator->validate([['type' => 'text', 'data' => ['body' => $text]]]));
        }
    }

    public function test_a_type_added_to_the_catalogue_is_in_its_description_and_schema(): void
    {
        $catalogue = new BlockCatalogue([
            ...BlockCatalogue::standard()->types,
            new BlockType('quote', [new BlockField('quote', BlockFieldType::Textarea, required: true, maxLength: 200, hint: 'The quotation.')]),
        ]);

        self::assertSame('quote', $catalogue->describe()[4]['type']);
        self::assertSame(['const' => 'quote'], $catalogue->blocksJsonSchema()['items']['oneOf'][4]['properties']['type']);
        self::assertSame(
            ['type' => 'string', 'maxLength' => 200, 'pattern' => BlockField::NOT_BLANK_PATTERN, 'description' => 'The quotation.'],
            $catalogue->blocksJsonSchema()['items']['oneOf'][4]['properties']['data']['properties']['quote'],
        );
        self::assertSame($catalogue->find('quote'), $catalogue->types[4]);
        self::assertNull($catalogue->find('video'));
    }

    public function test_a_shared_block_holds_the_catalogue_without_shared_blocks(): void
    {
        $catalogue = BlockCatalogue::standard()->without(BlockCatalogue::SHARED);
        $validator = new BlockValidator($catalogue);

        self::assertSame(['heading', 'text', 'image'], array_column($catalogue->describe(), 'type'));
        self::assertSame(['problems.where.block{index=1} » problems.blocks.unknownType{type=shared}'], Problems::flatten($validator->validate([['type' => 'shared', 'data' => ['shared_block' => '00000000-0000-4000-8000-000000000010']]])));
    }

    public function test_a_shared_block_is_named_by_its_translation_key(): void
    {
        $validator = new BlockValidator(BlockCatalogue::standard());

        self::assertSame([], $validator->validate([['type' => 'shared', 'data' => ['shared_block' => '00000000-0000-4000-8000-000000000010']]]));
        self::assertSame(['problems.where.blockOfType{index=1,type=shared} » problems.blocks.fieldSharedKey{field=shared_block}'], Problems::flatten($validator->validate([['type' => 'shared', 'data' => ['shared_block' => 'contact']]])));
        self::assertSame(['problems.where.blockOfType{index=1,type=shared} » problems.blocks.fieldRequired{field=shared_block}'], Problems::flatten($validator->validate([['type' => 'shared', 'data' => []]])));
    }
}
