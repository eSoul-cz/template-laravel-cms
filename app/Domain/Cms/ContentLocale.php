<?php

declare(strict_types=1);

namespace App\Domain\Cms;

/** A content language: lower-case ISO 639-1, with a region only when a site needs two variants of one language (de-at). */
final class ContentLocale
{
    public const string PATTERN = '/^[a-z]{2}(-[a-z]{2})?$/';

    public static function isValid(string $locale): bool
    {
        return preg_match(self::PATTERN, $locale) === 1;
    }

    /** `en_US` and `EN-us` become `en-us`; the result may still be invalid. */
    public static function normalise(string $locale): string
    {
        return strtolower(str_replace('_', '-', trim($locale)));
    }
}
