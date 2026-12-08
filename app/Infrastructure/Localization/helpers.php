<?php

declare(strict_types=1);

use Illuminate\Support\HtmlString;
use Lsr\TextCatalog\Translation\TextTranslator;

/*
 * The catalog in PHP code (docs/i18n.md), loaded through Composer's `autoload.files`: the same calls as `@langText` and `@langHtmlText` in Blade.
 */

/** @param array<int|string, bool|float|int|string|null> $format */
function langText(string $key, ?string $pluralKey = null, int $num = 1, array $format = []): string
{
    return app(TextTranslator::class)->langText($key, $pluralKey, $num, $format);
}

/**
 * HTML copy after the sanitizer, as `Htmlable`, so Blade's `{{ }}` and Filament render it without escaping it again.
 *
 * @param  array<int|string, bool|float|int|string|null>  $format
 */
function langHtmlText(string $key, array $format = []): HtmlString
{
    return new HtmlString(app(TextTranslator::class)->langHtmlText($key, $format));
}
