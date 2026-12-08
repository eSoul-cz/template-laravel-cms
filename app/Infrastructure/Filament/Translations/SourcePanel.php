<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Translations;

use App\Domain\Cms\Blocks\BlockCatalogue;
use App\Domain\Cms\Blocks\BlockFieldType;
use App\Infrastructure\Filament\CmsAdmin;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\SharedBlock;
use App\Infrastructure\Models\SiteLocale;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;

/**
 * Beside the form of a translation: the default language's version, read-only, block by block in the same order, with the
 * time it was last saved (ADR-0012 Decision 5).
 */
final class SourcePanel
{
    public static function make(): Section
    {
        return Section::make(langText('admin.translations.sourcePanel.heading'))
            ->description(static fn (Page|SharedBlock|null $record): ?string => self::description($record))
            ->collapsible()
            ->visible(static fn (Page|SharedBlock|null $record): bool => self::source($record) !== null)
            ->schema(static fn (Page|SharedBlock|null $record): array => self::entries(self::source($record)));
    }

    /** The default language's version of a translation; null for the default language's version, or with one language. */
    public static function source(Page|SharedBlock|null $record): Page|SharedBlock|null
    {
        if ($record === null || ! $record->exists || ! CmsAdmin::isMultilingual()) {
            return null;
        }

        $translations = Translations::of($record);

        return $translations->sourceOf($record->locale);
    }

    private static function description(Page|SharedBlock|null $record): ?string
    {
        $source = self::source($record);

        return $source === null ? null : langText('admin.translations.sourcePanel.description', format: [
            'language' => TranslationSwitcher::languageName($source->locale),
            'date' => $source->updated_at?->translatedFormat('j M Y H:i') ?? '',
        ]);
    }

    /** @return list<TextEntry> */
    private static function entries(Page|SharedBlock|null $source): array
    {
        if ($source === null) {
            return [];
        }

        $entries = $source instanceof Page
            ? [
                TextEntry::make('source_title')->label(langText('admin.translations.sourcePanel.field.title'))->state($source->title),
                TextEntry::make('source_description')->label(langText('admin.translations.sourcePanel.field.description'))->state($source->description)->placeholder('—'),
            ]
            : [TextEntry::make('source_name')->label(langText('admin.translations.sourcePanel.field.name'))->state($source->name)];

        foreach (array_values($source->blocks ?? []) as $index => $block) {
            $type = is_array($block) && is_string($block['type'] ?? null) ? $block['type'] : langText('admin.translations.sourcePanel.unknownBlockType');
            $entries[] = TextEntry::make("source_block_{$index}")
                ->label(langText('admin.translations.sourcePanel.block', format: ['number' => $index + 1, 'type' => $type]))
                ->state(self::texts(is_array($block) ? $block : [], $source->locale))
                ->listWithLineBreaks()
                ->placeholder('—');
        }

        return $entries;
    }

    /**
     * The texts of a block, as the editor translates them (its text fields; a shared block by its name in `$locale`).
     *
     * @param  array<array-key, mixed>  $block
     * @return list<string>
     */
    private static function texts(array $block, string $locale): array
    {
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        $type = is_string($block['type'] ?? null) ? resolve(BlockCatalogue::class)->find($block['type']) : null;

        if ($type?->name === BlockCatalogue::SHARED) {
            return [langText('admin.translations.sourcePanel.sharedBlock', format: [
                'name' => self::sharedBlockName($data['shared_block'] ?? null, $locale) ?? langText('admin.translations.sourcePanel.sharedBlockMissing'),
            ])];
        }

        $texts = [];

        foreach ($type->fields ?? [] as $field) {
            $value = $data[$field->name] ?? null;

            if (in_array($field->type, [BlockFieldType::Text, BlockFieldType::Textarea], true) && is_string($value) && $value !== '') {
                $texts[] = $value;
            }
        }

        return $texts;
    }

    /** The name of a shared block in the language of the page, else in the default language; null when it has neither. */
    private static function sharedBlockName(mixed $translationKey, string $locale): ?string
    {
        if ( ! is_string($translationKey)) {
            return null;
        }

        $names = SharedBlock::query()->where('translation_key', $translationKey)->pluck('name', 'locale');
        $default = SiteLocale::query()->where('position', 0)->orderBy('site_id')->value('locale');
        $name = $names->get($locale) ?? (is_string($default) ? $names->get($default) : null);

        return is_string($name) ? $name : null;
    }
}
