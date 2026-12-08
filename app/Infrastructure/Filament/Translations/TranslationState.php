<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Translations;

/** Where a page or shared block stands in one language of its sites (ADR-0012 Decision 5). */
enum TranslationState: string
{
    /** It has a version in the language (the default language's version is the source). */
    case Translated = 'translated';
    /** It has a version in the language, saved before the default language's version last was. */
    case Outdated = 'outdated';
    /** It has a version in the language, which is not published: the site shows the default language's version there. */
    case Draft = 'draft';
    /** The page's version in the language is deleted; it still holds the language, so it is restored, not translated again. */
    case Deleted = 'deleted';
    /** No version in the language: the site shows the default language's version there. */
    case FallsBack = 'falls_back';
    /** No version in the language, and the default language's page is not offered in the others. */
    case NotOffered = 'not_offered';
    /** No version in the language and none in the default language to fall back to. */
    case Missing = 'missing';

    /** The catalog key of the status word. */
    public function textKey(): string
    {
        return match ($this) {
            self::Translated => 'admin.translations.state.translated',
            self::Outdated => 'admin.translations.state.outdated',
            self::Draft => 'admin.translations.state.draft',
            self::Deleted => 'admin.translations.state.deleted',
            self::FallsBack => 'admin.translations.state.fallsBack',
            self::NotOffered => 'admin.translations.state.notOffered',
            self::Missing => 'admin.translations.state.missing',
        };
    }

    /** The status word in the language of the admin. */
    public function label(): string
    {
        return langText($this->textKey());
    }

    public function color(): string
    {
        return match ($this) {
            self::Translated => 'success',
            self::Outdated => 'warning',
            self::Draft => 'warning',
            self::Deleted => 'danger',
            self::FallsBack => 'info',
            self::NotOffered => 'gray',
            self::Missing => 'danger',
        };
    }

    /** Whether the language has a version of its own. */
    public function exists(): bool
    {
        return $this === self::Translated || $this === self::Outdated || $this === self::Draft;
    }
}
