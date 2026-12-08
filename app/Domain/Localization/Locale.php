<?php

declare(strict_types=1);

namespace App\Domain\Localization;

use InvalidArgumentException;

/**
 * One locale in its three spellings (docs/i18n.md): the catalog form `ll_CC` (`lang/locales.json`, gettext, PO files), the BCP 47 form
 * `ll-CC` (`<html lang>`, HTTP headers, `hreflang`, `Intl`) and the URL segment `ll`. The URL segment is also the locale Laravel
 * runs in (`App::setLocale()`), the form its own language files (`lang/<segment>/`) use.
 */
final readonly class Locale
{
    /** The language, lower case: the URL segment and the Laravel locale. */
    public string $segment;

    /** The BCP 47 tag. */
    public string $bcp47;

    public function __construct(public string $code)
    {
        if (preg_match('/^([a-z]{2,3})_([A-Z]{2})$/D', $code, $parts) !== 1) {
            throw new InvalidArgumentException(sprintf('The locale "%s" must have the form language_COUNTRY, for example cs_CZ.', $code));
        }

        $this->segment = $parts[1];
        $this->bcp47 = $parts[1] . '-' . $parts[2];
    }
}
