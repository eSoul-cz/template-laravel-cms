<?php

declare(strict_types=1);

use App\Domain\Localization\SupportedLocales;
use App\Infrastructure\Localization\CatalogHtmlSanitizer;

/*
 * The text catalog (lsr/text-catalog, docs/i18n.md). The locales come from lang/locales.json, the one place that names them.
 */

$locales = SupportedLocales::fromFile(base_path('lang/locales.json'));

return [
    // Canonical source-language NEON copy.
    'source_directory' => resource_path('text-catalog'),

    // Compiled PHP lookup cache: build output, created by `php artisan texts:cache:compile`.
    'cache_file' => base_path('bootstrap/cache/text-catalog.php'),

    // Gettext POT/PO/MO directory: `<locale>/LC_MESSAGES/<domain>.po`. The PO files are committed, the POT and MO files are build output.
    'language_directory' => lang_path('gettext'),

    // Root for the source references in the POT/PO files.
    'source_root' => base_path(),

    // The gettext domain of the catalog.
    'domain' => 'catalog',

    // The compiled locales, in the order of lang/locales.json, and the language the copy is written in.
    'locales' => $locales->codes(),
    'source_locale' => $locales->source->code,

    // Generated TypeScript modules for the frontend (lsr-text-catalog): build output. Only the Vue side of the addon reads them (resources/js/i18n);
    // a project without it (laravel-cms, laravel-filament) generates none.
    'frontend_directory' => is_dir(resource_path('js/i18n')) ? resource_path('js/i18n/generated') : null,

    // POT file path; null puts it in `<language_directory>/<domain>.pot`.
    'pot_file' => null,

    // Read the compiled PHP cache instead of the NEON files.
    'use_compiled_cache' => true,

    // Sanitizes the final output of `@langHtmlText`; without one the directive refuses.
    'sanitizer' => CatalogHtmlSanitizer::class,
];
